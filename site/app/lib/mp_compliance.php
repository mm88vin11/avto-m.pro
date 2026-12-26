<?php
if (!defined('AVTOM')) exit;

const MP_SOURCE_PARSER = 3;
const MP_WB_OEM_LABEL = 'OEM из описания';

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
    in_array($key, ['тнвэд', 'тнвэдкод','тнведкод','тнвэдеаэс', 'кодтнвэд', 'кодтнвэдеаэс', 'тнвед', 'кодтнвед', 'tnved', 'tnvedcode', 'codetnved', 'tnvedcodes', 'tnvedeaes', 'кодтоваратнвэд', 'кодтоваратнвэдеаэс', 'customscommoditycode', 'hscode'], true) => 'TNVED',
    in_array($key, ['окпд2', 'окпд', 'кодокпд', 'кодокпд2', 'okpd', 'okpd2', 'okpd2code','okpd2codes','codeokpd2','кодтовараокпд2','окпд2код'], true) => 'OKPD2',
    in_array($key, ['certificatenumber', 'conformitycertificatenumber'], true),
    (bool)preg_match('~^(?:номер|ссылкана|url)?(?:сертификат|сертификата|сертификаты)(?:соответствия|качества)?$~uD', $key) => 'Certificate',
    in_array($key, ['declarationnumber', 'conformitydeclarationnumber'], true),
    (bool)preg_match('~^(?:номер|ссылкана|url)?деклараци[яию](?:осоответствии|соответствия)?$~uD', $key) => 'Declaration',
    in_array($key, ['кодмаркировки', 'номермаркировки', 'markingcode', 'productmarkingcode'], true) => 'Marking',
    default => '',
  };
}

/** WB Content API returns OKPD2 in characteristic 15004292. Only use this
 * fallback on a card's own characteristics, never on a subject dictionary. */
function mp_wb_characteristic_name(array $field): string {
  $name=mp_fact_text($field['name'] ?? '');
  $id=$field['id'] ?? $field['charcID'] ?? null;
  if (($id===15004292 || $id==='15004292') && mp_regulatory_kind($name)==='') return 'ОКПД 2';
  return $name;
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

/** WB sometimes puts the OEM label at the end of the last paragraph. Parse the whole
 * list or nothing. An invalid second value must not make the first appear unique. */
function mp_wb_description_oem(array $card): array {
  $nm=mp_external_id($card['nmID'] ?? '');
  $sku=mp_fact_text($card['vendorCode'] ?? '');
  $text=$card['description'] ?? '';
  if ($nm==='' || $sku==='' || !is_string($text) || $text==='') return [];
  $label='[oо][eеэ][mм]';
  $text=preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu',"\n",$text);
  $text=trim(html_entity_decode(strip_tags($text),ENT_QUOTES|ENT_HTML5,'UTF-8'));
  if (preg_match_all('~\b'.$label.'\b~iu',$text)!==1 ||
      !preg_match('~(?:^|[.!?\r\n])\s*'.$label.'(?:[\h-]+номер[аы]?)?\h*[:：;=]\s*([A-Za-z0-9,;:\s-]{3,500})\.?\s*$~iuD',$text,$m,PREG_OFFSET_CAPTURE)) return [];
  $context=substr($text,0,$m[0][1]);
  if (preg_match('~\b(?:пример\b|для\s+примера\b|например\b|реклам|рекомендуем|смотрите|покупайте|предлагаем|промокод|друг(?:их|ую|ой)\s+(?:товар|детал)|не\s+(?:подход|совместим|использ|примен)|для\s+сравнения|аналог(?:а|и|ов)?\b|кросс[- ]?номер)~iu',$context)) return [];
  // A displaced label after a statement about the other side cannot safely identify this part.
  if (preg_match('~\b(?:с?лев(?:а|ая|ой|ый|ого|ую|ое)|с?прав(?:а|ая|ой|ый|ого|ую|ое)|left|right|lh|rh)\b~iu',$context)) return [];
  $barcodes=mp_fact_values($card['gtin'] ?? []);
  foreach ($card['sizes'] ?? [] as $size) $barcodes=array_merge($barcodes,mp_fact_values($size['skus'] ?? []));
  $reserved=[$nm,mb_strtoupper($sku),...$barcodes];
  $reserved=array_map(static fn($v)=>str_replace(['-','_',' '],'',(string)$v),$reserved);
  $gtins=mp_verified_gtins($barcodes);
  $numbers=[];
  foreach (preg_split('~\s*[,;:]\s*~u',trim($m[1][0])) as $token) {
    // BMW groups its eleven-digit numbers as 2 2 1 3 3. Never join arbitrary chunks.
    if (preg_match('~^[0-9]{2} [0-9]{2} [0-9] [0-9]{3} [0-9]{3}$~D',$token)) $token=str_replace(' ','',$token);
    if (!preg_match('~^(?=[A-Za-z0-9-]{5,50}$)(?=[A-Za-z0-9-]*[0-9])[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$~D',$token)) return [];
    $value=avito_oem_values($token)[0] ?? '';
    $plain=str_replace('-','',$value);
    if ($value==='' || in_array($plain,$reserved,true) || array_intersect(mp_verified_gtins([$plain]),$gtins)) return [];
    $numbers[$value]=$value;
  }
  return array_values($numbers);
}

/** Keep the list for review, but never pick the first of several OEMs for the single XML field.
 * Do not mirror the derived number in product_attrs: an obsolete number could survive a new card. */
function mp_apply_wb_description_oem(array $facts): array {
  unset($facts['attributes'][MP_WB_OEM_LABEL]);
  $values=$facts['wb_description_oem_candidates'] ?? [];
  if (count($values)!==1) return $facts;
  foreach ($facts['attributes'] ?? [] as $name=>$raw) {
    if (avito_oem_kind((string)$name) && mp_fact_values($raw)) return $facts;
  }
  $facts['attributes'][MP_WB_OEM_LABEL]=$values;
  return $facts;
}

/** avito_oem_kind also recognises long names in structured API fields. A fragment
 * of prose before a colon is not an attribute, even if it contains "OEM". */
function mp_description_oem_kind(string $name,string $value): int {
  $kind=avito_oem_kind($name);
  if (!$kind || preg_match('~[.!?;]~u',$name)) return 0;
  if (preg_match('~[oо][eеэ][mм]~iu',$name)
      && !preg_match('~^(?:номер[аы]?|код|артикул|оригинальныйномер)?[oо][eеэ][mм](?:номер[аы]?|код|артикул|number|no)?$~uD',avito_attr_key($name))) return 0;
  if (preg_match('~[,;|/]~u',$value)) return 0;
  return $kind;
}

/** These are explicit labels, never numbers inferred from unlabelled text. */
function mp_labelled_product_fields(string $description): array {
  $plain = preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu', "\n", $description);
  $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $out = [];
  foreach (preg_split('~\R~u', $plain) ?: [] as $line) {
    if (!preg_match('~^\s*[-*•\s]*([^:：=]{2,100})[:：=]\s*(.{1,500})$~uD', $line, $match)) continue;
    $label = trim($match[1], " *\t");
    if (mp_regulatory_kind($label) || mp_description_oem_kind($label,$match[2])) $out[$label][] = trim($match[2], " *\t");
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

function mp_wb_verdict_fields(array $card): array {
  $facts=[];
  // A delta can carry a current code directly while omitting the characteristics list.
  // Never grant this precedence to copied descriptions or retained earlier values.
  if (!is_array($card['characteristics'] ?? null)) {
    foreach (['tnved'=>'TNVED','okpd2'=>'OKPD2'] as $name=>$kind) {
      $raw=mp_code_values($kind,(array)($card[$name] ?? []));
      if (count($raw)!==1) continue;
      $value=avito_code_value($kind,$raw[0]);
      if ($value!=='' && $value!=='Не требуется') $facts['wb_direct_codes'][$kind]=$value;
    }
  }
  if ($numbers=mp_wb_description_oem($card)) $facts['wb_description_oem_candidates']=$numbers;
  if (isset($card['documents']['excludeDocuments'])) $facts['wb_exclude_documents']=$card['documents']['excludeDocuments']===true;
  if (is_array($card['documents']['overallVerdict'] ?? null)) {
    $facts['wb_verdict']=array_intersect_key($card['documents']['overallVerdict'],array_flip(['isFullyChecked','status','reason']));
  }
  if (is_bool($card['needKiz'] ?? null)) $facts['wb_need_kiz']=$card['needKiz'];
  if (is_bool($card['kizMarked'] ?? null)) $facts['wb_kiz_marked']=$card['kizMarked'];
  // WB returns a separate additional GTIN. Size barcodes are not proof of registration.
  if (is_string($card['gtin'] ?? null) && preg_match('~^(?:[0-9]{8}|[0-9]{12,14})$~D', trim($card['gtin']))) {
    $gtins=mp_verified_gtins([trim($card['gtin'])]);
    if ($gtins) $facts['wb_gtin']=$gtins[0];
  }
  return $facts;
}

function mp_wb_documents_complete(array $card): bool {
  if (($card['documents']['excludeDocuments'] ?? false)===true) return true;
  $items=$card['documents']['items'] ?? null;
  if ($items===null && is_array($card['documents'] ?? null) && array_is_list($card['documents'])) $items=$card['documents'];
  if ($items===null) return is_array($card['certificates'] ?? null);
  if (!is_array($items) || !array_is_list($items)) return false;
  foreach ($items as $item) {
    if (!is_array($item) || empty($item['type']) || mp_fact_text($item['number'] ?? '')==='') return false;
  }
  return true;
}

function mp_wb_documents(array $card): array {
  $items = $card['documents']['items'] ?? null;
  if (($card['documents']['excludeDocuments'] ?? false)===true) return [];
  if ($items===null && is_array($card['documents'] ?? null) && array_is_list($card['documents'])) $items=$card['documents'];
  if (!is_array($items)) return mp_structured_documents($card);
  unset($card['documents']);
  $docs=mp_structured_documents($card);
  foreach ($items as $item) {
    $type=(string)($item['type'] ?? '');
    if (in_array(strtolower($type),['certificate','declaration'],true) && !isset($item['verdict']) && !empty($item['status'])) {
      $docs=array_merge($docs,mp_structured_documents(['documents'=>[$item]]));
      continue;
    }
    $kind=['1'=>'Certificate','2'=>'Declaration','certificate'=>'Certificate','declaration'=>'Declaration'][strtolower($type)] ?? '';
    if (!$kind) continue;
    $verdict=$item['verdict'] ?? [];
    $endless=($item['isEndless'] ?? false) === true;
    $end=mp_fact_text($item['endDate'] ?? '');
    $passed=($verdict['verified'] ?? false) === true && ($verdict['status'] ?? null) === 1
      && (!array_key_exists('isEndless',$item) || $endless || $end!=='');
    $doc=mp_document_record(mp_fact_text($item['number'] ?? ''),$kind,'',$passed?'approved':'wb:unverified',
      $endless ? '' : $end);
    if ($doc) $docs[]=$doc+['starts'=>mp_fact_text($item['startDate'] ?? ''), 'reason'=>mp_fact_text($verdict['reason'] ?? '')];
  }
  return mp_merge_documents([],$docs);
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
        mp_fact_text($row['expire_date'] ?? $row['expireDate'] ?? $row['validUntil'] ?? $row['expired_date'] ?? $row['valid_until'] ?? $row['endDate'] ?? $row['activeToDate'] ?? '')
      );
      if ($record) {
        $start=mp_fact_text($row['issue_date'] ?? $row['startDate'] ?? $row['validFrom'] ?? $row['valid_from'] ?? $row['activeFromDate'] ?? '');
        if ($start!=='') $record['starts']=$start;
        $documents[] = $record;
      }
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

function mp_pending_key(string $id): string {
  $shop = shop_id('mp');
  return $shop ? 'shop-'.$shop.':'.$id : $id;
}

function mp_pending_card_sections(string $market, string $id): array {
  $stored = q_val('SELECT payload FROM mp_pending_cards WHERE market=? AND external_id=?', [$market, mp_pending_key($id)]);
  return $stored ? (json_decode($stored, true)['sections'] ?? []) : [];
}

/** Preserve an unlinked seller card for inspection without attaching it to a site product. */
function mp_save_pending_card(string $market, string $id, string $sku, array $sections): void {
  if ($id === '') throw new DomainException('API не вернул ID предложения.');
  $hasCompleteCertificates = array_key_exists('certificates', $sections);
  $sections = array_replace(mp_pending_card_sections($market, $id), mp_clean_product_payload($sections));
  if ($hasCompleteCertificates) unset($sections['certificates_partial']);
  $payload = json_encode(['shop_id'=>shop_id('mp'), 'external_id'=>$id, 'sku'=>$sku, 'sections'=>$sections], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
  if (strlen($payload) > 8_000_000) throw new DomainException('Ответ площадки слишком большой для сохранения предложения.');
  q('INSERT INTO mp_pending_cards (market,external_id,payload,fetched_at) VALUES (?,?,?,?)
    ON CONFLICT(market,external_id) DO UPDATE SET payload=excluded.payload,fetched_at=excluded.fetched_at', [$market, mp_pending_key($id), $payload, now()]);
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
  $docs = $observed = [];
  $boundary=count($older);
  foreach (array_merge(array_values($older),array_values($newer)) as $index=>$doc) {
    $id = cert_number_key($doc['number'] ?? '') ?: (string)($doc['url'] ?? '');
    if ($id === '') continue;
    $prior = $docs[$id] ?? [];
    if ($index >= $boundary) {
      // A refusal in the same API response takes precedence regardless of item order.
      // A later, independently verified response can still correct a previous rejection.
      $status=mb_strtolower(trim((string)($doc['status'] ?? '')));
      $rank=match($status) {
        '','listed'=>0, 'approved'=>1,
        'link:unknown','ymarket:unknown','ymarket:ambiguous','unknown'=>2,
        default=>3,
      };
      if (($observed[$id] ?? 0)>$rank) continue;
      if (($observed[$id] ?? 0)===1 && $rank===1) {
        foreach (['starts','expires'] as $field) {
          if (empty($prior[$field]) || empty($doc[$field]) || $prior[$field]===$doc[$field]) continue;
          // Two different validity periods in one response cannot renew each other.
          $doc['status']='conflicting-dates';
          $rank=3;
        }
      }
      $observed[$id]=$rank;
    }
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

/** Split a delimited list only when each part is a valid code of the same kind. */
function mp_code_values(string $kind,array $values): array {
  $out=[];
  foreach (mp_fact_values($values) as $raw) {
    $parts=preg_split('~\s*[,;\r\n]+\s*~u',$raw,-1,PREG_SPLIT_NO_EMPTY);
    if (count($parts)>1 && preg_match('~^[0-9.\s,;]+$~uD',$raw)
        && !array_filter($parts,static fn($v)=>avito_code_value($kind,$v)==='')) {
      foreach ($parts as $v) $out[$v]=$v;
    } else $out[$raw]=$raw;
  }
  return array_values($out);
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
    'codes' => ['TNVED'=>mp_code_values('TNVED',(array)($codes['TNVED'] ?? [])), 'OKPD2'=>mp_code_values('OKPD2',(array)($codes['OKPD2'] ?? []))],
    'documents' => $documents,
  ];
}

function mp_save_product_facts(int $id, string $market, string $externalId, array $facts, bool $documentsComplete = true, bool $attributesComplete = true): bool {
  if ($externalId === '') return false;
  $previous = q_one('SELECT external_id, payload FROM mp_product_content WHERE product_id=? AND market=?', [$id, $market]);
  $missingMarking = $market==='ozon' && (empty($facts['ozon_marking_complete']) || empty($facts['ozon_marking']) ||
    count(array_filter(array_column($facts['ozon_marking'],'is_marking'), 'is_bool')) !== count($facts['ozon_marking']));
  if (($previous['external_id'] ?? '') === $externalId && (!$documentsComplete || !$attributesComplete || $missingMarking)) {
    $previousFacts = (array)json_decode($previous['payload'], true);
    if ($missingMarking && (!empty($previousFacts['ozon_marking_required_pending']) ||
        in_array(true,array_column($previousFacts['ozon_marking'] ?? [],'is_marking'),true))) {
      // A failed refresh cannot lift an existing requirement. Never copy an old GTIN or matching code.
      $facts['ozon_marking_required_pending']=true;
    }
    if (!$documentsComplete) {
      $facts['documents'] = mp_merge_documents($previousFacts['documents'] ?? [], $facts['documents']);
      $facts += array_intersect_key($previousFacts, array_flip(['wb_exclude_documents','wb_verdict']));
    }
    if (!$attributesComplete) {
      $facts['attributes'] += $previousFacts['attributes'] ?? [];
      $facts += array_intersect_key($previousFacts, array_flip(['wb_need_kiz','wb_kiz_marked']));
      foreach ($facts['codes'] as $code => $values) if (!$values) {
        $older = $previousFacts['codes'][$code] ?? [];
        $defaults = array_merge($facts['ozon_default_codes'][$code] ?? [], $previousFacts['ozon_marking_codes'][$code] ?? []);
        $facts['codes'][$code] = $defaults ? array_values(array_filter($older,
          static fn($value)=>!in_array(avito_code_value($code,(string)$value),$defaults,true))) : $older;
      }
    }
  }
  if ($market==='wb') $facts=mp_apply_wb_description_oem($facts);
  $facts['attributes_complete'] = $attributesComplete;
  $facts['documents_complete'] = $documentsComplete;
  $facts['source_parser'] = MP_SOURCE_PARSER;
  $payload = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
  if (strlen($payload) > 2_000_000) throw new DomainException('Ответ площадки слишком большой для сохранения карточки.');
  q('INSERT INTO mp_product_content (product_id, market, external_id, payload, fetched_at) VALUES (?,?,?,?,?)
    ON CONFLICT(product_id,market) DO UPDATE SET external_id=excluded.external_id, payload=excluded.payload, fetched_at=excluded.fetched_at',
    [$id, $market, $externalId, $payload, now()]);
  return ($previous['payload'] ?? null) !== $payload || ($previous['external_id'] ?? null) !== $externalId;
}

/** v4 lists numeric IDs, not just objects. A default is not a seller declaration. */
function mp_ozon_default_ids(array $card): array {
  $defaults = [];
  foreach ($card['attributes_with_defaults'] ?? [] as $field) {
    $id = (int)(is_array($field) ? ($field['id'] ?? 0) : $field);
    if ($id) $defaults[$id] = true;
  }
  return $defaults;
}

function mp_ozon_explicit_attributes(array $card): array {
  $defaults = mp_ozon_default_ids($card);
  return array_filter((array)($card['attributes'] ?? []), static fn($field) => !isset($defaults[(int)($field['id'] ?? $field['attribute_id'] ?? 0)]));
}

function mp_ozon_default_codes(array $card): array {
  return mp_ozon_classifications(array_diff_key((array)($card['attributes'] ?? []),mp_ozon_explicit_attributes($card)));
}

// Ozon Seller v4 returns numeric attribute IDs even when the category dictionary is unavailable.
// Read only explicit values, never dictionary_value_id, defaults, other products or unlabelled text.
function mp_ozon_classifications(array $attributes): array {
  $codes = [];
  foreach ($attributes as $field) {
    $kind = [22232=>'TNVED',23541=>'OKPD2'][(int)($field['id'] ?? $field['attribute_id'] ?? 0)] ?? null;
    if (!$kind) continue;
    foreach (mp_code_values($kind,(array)($field['values'] ?? [])) as $raw) {
      $value = avito_code_value($kind, $raw);
      if ($value !== '' && $value !== 'Не требуется') $codes[$kind][] = $value;
    }
  }
  return $codes;
}

/** Labels are inspected only on the bound product. Keep every distinct code and its source. */
function mp_code_evidence(string $market,array $card): array {
  $evidence=['codes'=>[]];
  $record=static function(string $field,string $kind,$values) use (&$evidence): array {
    if (!in_array($kind,['TNVED','OKPD2'],true)) return [];
    $valid=[];
    foreach (mp_code_values($kind,(array)$values) as $raw) {
      $value=avito_code_value($kind,$raw);
      if ($value!=='' && $value!=='Не требуется') $valid[$value]=$value;
    }
    if (!$valid) return [];
    $old=$evidence['codes'][$kind][$field] ?? [];
    $evidence['codes'][$kind][$field]=array_values(array_unique(array_merge($old,array_values($valid))));
    if ($field==='characteristics' && count($valid)>1) $evidence['wb_multiple'][$kind]=true;
    return array_values($valid);
  };
  if ($market==='wb') {
    $evidence['wb_subject_id']=(int)($card['subjectID'] ?? 0);
    foreach ($card['characteristics'] ?? [] as $field) {
      if (!is_array($field)) continue;
      $name=(string)($field['name'] ?? '');
      $kind=mp_regulatory_kind(mp_wb_characteristic_name($field));
      if (!in_array($kind,['TNVED','OKPD2'],true)) continue;
      $values=$field['value'] ?? $field['values'] ?? [];
      $codes=$record('characteristics',$kind,$values);
      $evidence['wb_fields'][$kind][]=[
        'id'=>(int)($field['id'] ?? $field['charcID'] ?? 0), 'name'=>$name, 'values'=>$codes,
      ];
    }
    foreach ($card['documents']['items'] ?? [] as $doc) {
      $key='type='.(int)($doc['type'] ?? 0).',verified='.(int)($doc['verdict']['verified'] ?? false).',status='.(int)($doc['verdict']['status'] ?? 0);
      $evidence['wb_documents'][$key]=($evidence['wb_documents'][$key] ?? 0)+1;
    }
    if (isset($card['documents']['overallVerdict']['status'])) $evidence['wb_status']=(int)$card['documents']['overallVerdict']['status'];
    unset($card['characteristics']);
  } elseif ($market==='ozon') {
    $explicit=mp_ozon_explicit_attributes($card);
    foreach (mp_ozon_classifications($explicit) as $kind=>$values) $record('attribute_id',$kind,$values);
    $evidence['ozon_defaults']=mp_ozon_default_codes($card);
    foreach ($explicit as $field) {
      if ((int)($field['id'] ?? 0)!==4191) continue;
      foreach (mp_labelled_product_fields((string)($field['values'][0]['value'] ?? '')) as $name=>$values) {
        $record('description',mp_regulatory_kind($name),$values);
      }
    }
    $card['attributes']=$explicit;
  } elseif ($market==='ymarket') {
    foreach ($card['commodityCodes'] ?? [] as $field) {
      $record('commodityCodes',mp_regulatory_kind((string)($field['type'] ?? '')),$field['code'] ?? []);
    }
    unset($card['commodityCodes']);
  }
  foreach (mp_labelled_product_fields((string)($card['description'] ?? '')) as $name=>$values) {
    $record('description',mp_regulatory_kind($name),$values);
  }
  foreach (mp_structured_product_attributes($card) as $name=>$values) $record('fields',mp_regulatory_kind($name),$values);
  return $evidence;
}

/** Recheck historical responses off the request path. Neither API calls nor database writes. */
function mp_reparsed_sources(?array $ids=null,?int $shop=null,bool $includeCurrent=false): Generator {
  if ($ids===[]) return;
  require_once __DIR__.'/mp_prices.php';
  require_once __DIR__.'/mp_seller_content.php';
  $where=$ids===null ? '' : ' AND c.product_id IN ('.implode(',',array_map('intval',$ids)).')';
  if ($shop!==null) $where.=' AND i.shop_id='.(int)$shop;
  if (!$includeCurrent) $where.=" AND coalesce(json_extract(c.payload,'$.source_parser'),0)<".MP_SOURCE_PARSER;
  $sql="SELECT c.*,i.offer_code,i.shop_id,p.payload AS card,o.payload AS info,
      d.payload AS certificates,dp.payload AS certificates_partial
    FROM mp_product_content c JOIN mp_product_ids i ON i.product_id=c.product_id AND i.market=c.market
      AND i.external_id=c.external_id AND i.retired=0
    LEFT JOIN mp_product_payloads p ON p.product_id=c.product_id AND p.market=c.market AND p.external_id=c.external_id
      AND p.fetched_at>=c.fetched_at AND p.section=CASE c.market WHEN 'wb' THEN 'card' WHEN 'ozon' THEN 'attributes' ELSE 'offer_mapping' END
    LEFT JOIN mp_product_payloads o ON c.market='ozon' AND o.product_id=c.product_id AND o.market=c.market
      AND o.external_id=c.external_id AND o.section='offer' AND o.fetched_at>=c.fetched_at
    LEFT JOIN mp_product_payloads d ON c.market<>'wb' AND d.product_id=c.product_id AND d.market=c.market
      AND d.external_id=c.external_id AND d.section='certificates' AND d.fetched_at>=c.fetched_at
    LEFT JOIN mp_product_payloads dp ON c.market<>'wb' AND dp.product_id=c.product_id AND dp.market=c.market
      AND dp.external_id=c.external_id AND dp.section='certificates_partial' AND dp.fetched_at>=c.fetched_at
    WHERE c.market IN ('wb','ozon','ymarket') AND (p.product_id IS NOT NULL OR o.product_id IS NOT NULL)".$where;
  foreach (q($sql) as $row) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $market=$row['market'];
    $external=(string)$row['external_id'];
    $offer=(string)$row['offer_code'];
    $facts=json_decode($row['payload'],true);
    $card=json_decode($row['card'] ?? '[]',true,512,JSON_BIGINT_AS_STRING);
    if (!is_array($facts) || !is_array($card) || $external==='') continue;
    $before=$facts;
    $documents=[];
    if ($market==='wb') {
      if (mp_external_id($card['nmID'] ?? '')!==$external
          || (isset($card['vendorCode']) && trim((string)$card['vendorCode'])!==$offer)) continue;
      $facts=mp_wb_verdict_fields($card)+$facts;
      $documents=mp_wb_documents($card);
      if (($card['documents']['excludeDocuments'] ?? false)===true) $facts['documents']=[];
    } elseif ($market==='ozon') {
      $info=json_decode($row['info'] ?? '[]',true,512,JSON_BIGINT_AS_STRING);
      if (!is_array($info) || (!$card && !$info)) continue;
      foreach ([$card,$info] as $item) {
        if (!$item) continue;
        if (mp_external_id($item['id'] ?? $item['product_id'] ?? '')!==$external
            || (isset($item['offer_id']) && (string)$item['offer_id']!==$offer)) continue 2;
      }
      $card+=$info;
      $index=mp_ozon_binding_index([$offer=>['external_id'=>$external,'payload'=>$info,'attribute_sku'=>$card['sku'] ?? '']]);
      foreach (['certificates','certificates_partial'] as $section) {
        foreach (json_decode($row[$section] ?? '[]',true,512,JSON_BIGINT_AS_STRING) ?: [] as $entry) {
          $link=$entry['binding'] ?? [];
          if (!$link || !is_array($entry['certificate'] ?? null)) continue;
          $id=isset($link['product_id']) ? mp_external_id($link['product_id']) : mp_ozon_binding_product($link,$index);
          if ($id!==$external || (isset($link['offer_id']) && (string)$link['offer_id']!==$offer)) continue;
          if ($doc=mp_ozon_certificate_document($entry['certificate'],$link)) $documents[]=$doc;
        }
      }
    } else {
      $card=$card['offer'] ?? [];
      $business=explode(':',$external,2)[0];
      if ($offer==='' || (string)($card['offerId'] ?? '')!==$offer || mp_external_id($business)===''
          || mp_ymarket_offer_id($business,$offer)!==$external) continue;
      $numbers=mp_fact_values($card['certificates'] ?? []);
      foreach (['certificates','certificates_partial'] as $section) {
        foreach (json_decode($row[$section] ?? '[]',true) ?: [] as $entry) {
          if (in_array(mp_fact_text($entry['number'] ?? ''),$numbers,true) && ($doc=mp_ymarket_verified_document($entry))) $documents[]=$doc;
        }
      }
    }
    $evidence=mp_code_evidence($market,$card);
    foreach (['TNVED','OKPD2'] as $kind) {
      $defaults=$evidence['ozon_defaults'][$kind] ?? [];
      $values=$seen=[];
      foreach ($facts['codes'][$kind] ?? [] as $raw) {
        $value=avito_code_value($kind,(string)$raw);
        if (in_array($value,$defaults,true)) continue;
        $values[]=$raw;
        $seen[$value]=true;
      }
      foreach ($evidence['codes'][$kind] ?? [] as $source) foreach ($source as $value) {
        if (isset($seen[$value])) continue;
        $values[]=$value;
        $seen[$value]=true;
      }
      $facts['codes'][$kind]=$values;
    }
    $facts['documents']=mp_merge_documents($facts['documents'] ?? [],$documents);
    $facts['attributes']=mp_merge_named_values($facts['attributes'] ?? [],avito_part_payload_attributes($market,$card));
    // A later complete import is authoritative, even when the field was deliberately cleared.
    $version=(int)($before['source_parser'] ?? 0);
    // Version 3 only adds WB description candidates. Do not replay the version 2
    // migration over classifications, documents or attributes of a complete response.
    if ($version>=2) {
      $facts=$before;
      if ($market==='wb' && $version<3 && ($numbers=mp_wb_description_oem($card))) {
        $facts['wb_description_oem_candidates']=$numbers;
      }
    }
    if ($market==='wb' && $version<3) $facts=mp_apply_wb_description_oem($facts);
    yield ['product_id'=>(int)$row['product_id'],'market'=>$market,'external_id'=>$external,'shop_id'=>(int)$row['shop_id'],
      'before'=>$before,'after'=>$facts,'changed'=>$facts!=$before,'evidence'=>$evidence,
      'original'=>$row['payload'],'fetched_at'=>$row['fetched_at']];
  }
}

/**
 * Older imports kept the original title only in the seller response. Read the
 * small JSON projection from the same import as the facts, never by local SKU.
 * A missing vendorCode in a WB delta is allowed if the immutable nmID matches.
 */
function mp_source_card_fields(array $row): array {
  $wb=$row['market']==='wb';
  if (!$wb && $row['market']!=='ozon') return [];
  $result=$wb ? ['title'=>'','wb_oem_fields'=>[]] : ['title'=>''];
  foreach ([$row['card_fields'],$row['offer_fields']] as $json) {
    if (!$json) continue;
    $fields=json_decode($json,true,512,JSON_BIGINT_AS_STRING);
    if (!is_array($fields)) continue;
    $external=$fields[0] ?? ($wb ? '' : ($fields[3] ?? ''));
    $offer=$fields[1] ?? '';
    if ((!is_int($external) && !is_string($external)) || (string)$external!==$row['external_id']
        || (!is_string($offer) && !is_int($offer))
        || (trim((string)$offer)!=='' && trim((string)$offer)!==$row['offer_code'])) continue;
    $name=$fields[2] ?? '';
    if (is_string($name)) $result['title']=trim(preg_replace('~\s+~u',' ',mp_fact_text($name)));
    if (!$wb) {
      if ($result['title']!=='') break;
      continue;
    }
    if (is_string($row['wb_description']??null)) $result['description']=$row['wb_description'];
    // Keep explicit OEM fields separate from labels found in the description.
    // Do not promote vendorCode, part numbers, GTIN or an unlabelled digit string.
    $oem=[];
    foreach ((array)($fields[3] ?? []) as $field) {
      $label=mp_fact_text($field['name'] ?? '');
      if ($label!=='' && avito_oem_kind($label)===1)
        $oem=mp_merge_named_values($oem,[$label=>$field['value'] ?? $field['values'] ?? []]);
    }
    foreach ([4=>'oem',5=>'oemNumber',6=>'originalPartNumber'] as $index=>$label) {
      if (isset($fields[$index])) $oem=mp_merge_named_values($oem,[$label=>$fields[$index]]);
    }
    $result['wb_oem_fields']=array_filter($oem);
    // A delta can omit the descriptive fields. Carry only the verified
    // predecessor of this exact nmID, never a cleared or unmatched response.
    if (!empty($row['partial_fields'])) {
      $prior=json_decode($row['partial_fields'],true);
      if (!isset($fields[2]) && is_string($prior['title'] ?? null)) $result['title']=$prior['title'];
      if (!isset($fields[3]) && !$result['wb_oem_fields'] && is_array($prior['wb_oem_fields'] ?? null))
        $result['wb_oem_fields']=$prior['wb_oem_fields'];
    }
    break;
  }
  return $result;
}

function mp_source_card_sql(bool $evidence): array {
  // The primary key (product_id,market,section) bounds each join to one row.
  // Fetch names and evidence in bulk, without decoding photos or descriptions.
  $oem=$evidence ? ",'$.characteristics','$.oem','$.oemNumber','$.originalPartNumber'" : '';
  $columns = "CASE WHEN c.market='wb' THEN json_extract(a.payload,'$.nmID','$.vendorCode','$.title'$oem)
      WHEN c.market='ozon' THEN json_extract(a.payload,'$.id','$.offer_id','$.name','$.product_id') END AS card_fields,
    CASE WHEN c.market='ozon' THEN json_extract(o.payload,'$.id','$.offer_id','$.name','$.product_id') END AS offer_fields,
    CASE WHEN c.market='wb' AND NOT coalesce(json_extract(c.payload,'$.attributes_complete'),0)
      THEN json_extract(c.payload,'$.wb_partial_fields') END AS partial_fields";
  $joins=" LEFT JOIN mp_product_payloads a ON a.product_id=c.product_id AND a.market=c.market
      AND a.section=CASE c.market WHEN 'wb' THEN 'card' WHEN 'ozon' THEN 'attributes' END
      AND a.external_id=c.external_id AND a.fetched_at>=c.fetched_at
    LEFT JOIN mp_product_payloads o ON c.market='ozon' AND o.product_id=c.product_id AND o.market=c.market
      AND o.section='offer' AND o.external_id=c.external_id AND o.fetched_at>=c.fetched_at";
  return [$columns,$joins];
}

function mp_product_sources(?array $ids = null, bool $withWbDescription = false): array {
  if ($ids === []) return [];
  $where = $ids === null ? '' : ' WHERE c.product_id IN (' . implode(',', array_map('intval', $ids)) . ')';
  $out = [];
  [$columns,$joins]=mp_source_card_sql(true);
  // Только при сборке объявления. Тот же JOIN проверяет внешний ID и свежесть карточки.
  if ($withWbDescription)
    $columns.=", CASE WHEN c.market='wb' AND json_type(a.payload,'$.description')='text'
      THEN substr(json_extract(a.payload,'$.description'),1,16000) END AS wb_description";
  $columns.=",
    CASE WHEN c.market='ozon' AND NOT coalesce(json_extract(c.payload,'$.attributes_complete'),0)
    AND NOT coalesce(json_extract(c.payload,'$.ozon_attributes_parsed'),0)
    AND CAST(json_extract(a.payload,'$.id') AS TEXT)=c.external_id
    AND coalesce(CAST(json_extract(a.payload,'$.offer_id') AS TEXT),i.offer_code)=i.offer_code
    THEN json_object('attributes',json_extract(a.payload,'$.attributes'),'attributes_with_defaults',json_extract(a.payload,'$.attributes_with_defaults')) END AS saved_attrs";
  foreach (q("SELECT c.*, i.offer_code, i.shop_id, $columns, EXISTS(SELECT 1 FROM mp_product_payloads r WHERE r.product_id=c.product_id AND r.market=c.market AND r.external_id=c.external_id) AS payload_sections
    FROM mp_product_content c JOIN mp_product_ids i
    ON i.product_id=c.product_id AND i.market=c.market AND i.external_id=c.external_id AND i.retired=0$joins"
    . $where . " ORDER BY CASE c.market WHEN 'wb' THEN 0 WHEN 'ozon' THEN 1 ELSE 2 END") as $row) {
    $facts = json_decode($row['payload'], true);
    if (is_array($facts) && !empty($row['saved_attrs'])) {
      foreach (mp_ozon_classifications(mp_ozon_explicit_attributes(json_decode($row['saved_attrs'],true) ?: [])) as $kind=>$values) {
        if (empty($facts['codes'][$kind])) $facts['codes'][$kind] = array_values(array_unique($values));
      }
    }
    if (!is_array($facts)) continue;
    // Binding metadata must always come from the active relation, never from a seller payload.
    $shop=(int)$row['shop_id'];
    $market=$row['market'];
    $external=(string)$row['external_id'];
    $out[(int)$row['product_id']][$market] = [
      'shop_id'=>$shop, 'external_id'=>$external, 'offer_code'=>$row['offer_code'],
      'missing'=>isset(setting_global("mp_missing_ids.$shop.$market")[$external]),
      'fetched_at'=>$row['fetched_at'], 'payload_sections'=>(int)$row['payload_sections'],
    ] + mp_source_card_fields($row) + $facts;
  }
  return $out;
}
