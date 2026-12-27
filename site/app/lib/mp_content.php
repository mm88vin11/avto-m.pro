<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__ . '/marketplace.php';
require_once __DIR__ . '/mp_cross_shop.php';
require_once __DIR__ . '/mp_catalog_rules.php';
require_once __DIR__ . '/mp_seller_content.php';

/** Import in two passes. Keep only IDs and offsets in memory once the buffer reaches 2 MiB. */
final class MpImportRows {
  private SplTempFileObject $file;
  public function __construct() { $this->file = new SplTempFileObject(2097152); }
  public function append(array $card): int {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $offset = $this->file->ftell();
    $line = json_encode($card, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    if ($offset === false || $this->file->fwrite($line) !== strlen($line)) throw new RuntimeException('Недостаточно места для импорта.');
    return $offset;
  }
  public function read(?int $offset = null): array {
    if ($offset !== null && $this->file->fseek($offset) !== 0) throw new RuntimeException('Не удалось прочитать временный файл импорта.');
    $line = $this->file->fgets();
    if (!$line) throw new RuntimeException('Неполный временный файл импорта.');
    return json_decode($line,true,512,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
  }
}

function mp_card_text($value) {
  $plain = preg_replace('~<(?:br\s*/?|/p)>~i', "\n", (string)$value);
  return trim(html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function mp_wb_auto_subjects(string $base,array $headers): array {
  $cache=setting_raw('wb_auto_subjects') ?: [];
  if (($cache['at'] ?? 0)>time()-604800) return $cache['subjects'] ?? [];
  try {
    $r=mp_http('GET',$base.'/content/v2/object/parent/all?locale=ru',$headers,null,10);
    $auto=[];
    foreach ($r['data'] ?? [] as $parent) {
      $name=search_norm((string)($parent['name'] ?? ''));
      if (!preg_match('~автотовар|автозапчаст|авто и мото|автомобильные товары|товары для авто~u',$name) || empty($parent['id'])) continue;
      for ($offset=0;$offset<10000;$offset+=1000) {
        $url=$base.'/content/v2/object/all?'.http_build_query(['locale'=>'ru','parentID'=>(int)$parent['id'],'limit'=>1000,'offset'=>$offset]);
        $response=mp_http('GET',$url,$headers,null,10);
        $subjects=$response['data'] ?? [];
        foreach ($subjects as $row) if (!empty($row['subjectID'])) $auto[(int)$row['subjectID']]=$parent['name'];
        if (count($subjects)<1000) break;
      }
    }
    if ($auto) setting_save('wb_auto_subjects',['at'=>time(),'subjects'=>$auto]);
    return $auto ?: ($cache['subjects'] ?? []);
  } catch (RuntimeException $e) { return $cache['subjects'] ?? []; }
}

function mp_wb_barcodes(array $sizes): string {
  $barcodes=[];
  foreach ($sizes as $size) foreach ((array)($size['skus'] ?? []) as $raw) {
    if (!is_string($raw) && !is_int($raw)) continue;
    $code = trim((string)$raw);
    // Seller barcodes can be internal identifiers and need not pass a GTIN checksum.
    if (preg_match('~^[\p{L}0-9][\p{L}0-9._/-]{2,63}$~uD',$code)) $barcodes[$code]=$code;
  }
  $selected=[];
  $length=0;
  foreach ($barcodes as $barcode) {
    $length+=strlen($barcode)+($selected ? 2 : 0);
    if ($length>PRODUCT_TRADE_CODE_LIMIT) break;
    $selected[]=$barcode;
  }
  return implode(', ',$selected);
}

function mp_wb_dimensions(array $card): array {
  $values=[];
  foreach ($card['characteristics'] ?? [] as $field) {
    $dimension=product_dimension_attribute((string)($field['name'] ?? ''));
    $raw=array_values((array)($field['value'] ?? []));
    if (!$dimension || count($raw)!==1) continue;
    [$code,$unit]=$dimension;
    if ($amount=product_dimension_amount($raw[0],$unit)) $values[$code]=$amount;
  }
  $package=$card['dimensions'] ?? [];
  if (($package['isValid'] ?? true) === false) return $values;
  foreach (['length'=>'package-length','height'=>'package-height','width'=>'package-width','weightBrutto'=>'package-weight'] as $field=>$code) {
    if ($amount=product_dimension_amount($package[$field] ?? null,PRODUCT_DIMENSIONS[$code][1])) $values[$code]=$amount;
  }
  return $values;
}

/** Explicit OEM attributes supersede a copied label in the WB description.
 * Regulatory fields are never ranked by their order in the response. */
function mp_wb_seller_fields(array $attrs,array $card): array {
  $attrs=mp_merge_named_values($attrs,mp_structured_product_attributes($card));
  $attrs=mp_merge_named_values($attrs,avito_part_payload_attributes('wb',$card));
  $labels=mp_labelled_product_fields((string)($card['description'] ?? ''));
  foreach ($attrs as $label=>$values) {
    if (avito_oem_kind((string)$label)!==1 || !mp_fact_values($values)) continue;
    foreach (array_keys($labels) as $name) if (avito_oem_kind((string)$name)===1) unset($labels[$name]);
    break;
  }
  return mp_merge_named_values($attrs,$labels);
}

function mp_wb_content($token, array $resume = [], ?array &$latest = null) {
  $base = cfg('wb_content_api') ?: 'https://content-api.wildberries.ru';
  $headers=['Authorization: '.$token];
  $auto=mp_wb_auto_subjects($base,$headers);
  foreach (mp_wb_cards($base,$headers,$resume,$latest) as $c) {
    $attrs = []; $photos = [];
    foreach ($c['characteristics'] ?? [] as $a) {
      if (!is_array($a)) continue;
      $name=mp_wb_characteristic_name($a);
      $values = mp_fact_values($a['value'] ?? $a['values'] ?? []);
      if ($name!=='' && $values) $attrs = mp_merge_named_values($attrs, [$name => $values]);
    }
    $dimensions=mp_wb_dimensions($c);
    foreach (array_keys($attrs) as $name) {
      if (($dimension=product_dimension_attribute($name)) && isset($dimensions[$dimension[0]])) unset($attrs[$name]);
    }
    $attrs+=$dimensions;
    if (!empty($c['tnved'])) $attrs['ТН ВЭД ЕАЭС'] ??= $c['tnved'];
    if (!empty($c['okpd2'])) $attrs['ОКПД 2'] ??= $c['okpd2'];

    $sizes = $c['sizes'] ?? [];
    if (!empty($c['gtin'])) array_unshift($sizes, ['skus'=>[$c['gtin']]]);
    if ($barcode=mp_wb_barcodes($sizes)) $attrs['trade-ean']=$barcode;
    foreach ($c['photos'] ?? [] as $p) {
      foreach (['big','c516x688','square','c246x328'] as $variant) {
        if (!empty($p[$variant]) && mp_photo_url_ok($p[$variant])) { $photos[]=$p[$variant]; break; }
      }
    }
    $attrs = mp_wb_seller_fields($attrs,$c);
    $docs = mp_wb_documents($c);
    $facts = mp_product_facts($attrs, [], $docs);
    $documentsComplete = mp_wb_documents_complete($c);
    $facts += mp_wb_verdict_fields($c);
    $externalId=mp_external_id($c['nmID'] ?? '');
    $link=$externalId!=='' ? 'https://www.wildberries.ru/catalog/'.$externalId.'/detail.aspx' : '';
    yield [$c['vendorCode'] ?? '', $c['description'] ?? '', $attrs, $photos, $c['title'] ?? '', $c['subjectName'] ?? '',
      $link, $c['brand'] ?? '', $externalId,$auto[$c['subjectID'] ?? 0] ?? '', $facts, $documentsComplete,
      is_array($c['characteristics'] ?? null), ['card' => $c]];
  }
}

function mp_ozon_content(array $cfg, array &$errors): Generator {
  $base = rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru', '/');
  $headers = ['Client-Id: ' . $cfg['ozon_client_id'], 'Api-Key: ' . $cfg['ozon_api_key']];
  $errorsBefore=count($errors);
  $offers = mp_ozon_fetch($cfg['ozon_client_id'], $cfg['ozon_api_key'], true, $errors);
  $listingComplete = count($errors)===$errorsBefore;
  $missing = count(array_filter($offers, static fn($offer) => !array_key_exists('payload', $offer)));
  if ($missing) $errors[] = 'Ozon · сведения о ' . $missing . ' товарах отсутствовали в ответе метода /v3/product/info/list.';
  $details = [];
  $rows = new MpImportRows();
  mp_ozon_product_details($base,$headers,array_keys($offers),$errors,static function ($sku,$row) use (&$offers,&$details,$rows) {
    $details[$sku] = $rows->append($row);
    $card = $row['card'];
    if (empty($offers[$sku]['external_id']) || mp_external_id($card['id'] ?? '') !== $offers[$sku]['external_id']) return;
    $attributeSku = mp_external_id($card['sku'] ?? '');
    if ($attributeSku === '') return;
    $offers[$sku]['attribute_sku'] = $attributeSku;
    if ($offers[$sku]['url']==='') $offers[$sku]['url']='https://www.ozon.ru/product/'.$attributeSku.'/';
  });
  $documentsComplete = true;
  $documentPayloads = [];
  $documents = [];
  try { mp_ozon_certificates($base, $headers, $documentPayloads, $documents, $offers); }
  catch (RuntimeException $error) {
    $documentsComplete = false;
    $errors[] = 'Ozon · документы: ' . $error->getMessage();
  }
  $marking = mp_ozon_marking_by_product($base,$headers,$offers,$errors);
  foreach ($offers as $sku => $offer) {
    $detailsRow = isset($details[$sku]) ? $rows->read($details[$sku]) : [];
    $card = $detailsRow['card'] ?? [];
    $attrs = $detailsRow['attrs'] ?? [];
    $id = $offer['external_id'];
    if ($card && mp_external_id($card['id'] ?? '') !== $id) {
      $errors[] = 'Ozon · ' . $sku . ': ID характеристик не совпадает с ID товара.';
      $card = $attrs = $detailsRow = [];
    }
    $info = $offer['payload'] ?? [];
    $description = trim((string)($info['description'] ?? '')) ?: trim((string)($info['marketing_description'] ?? ''));
    if ($description==='') $description = $detailsRow['description'] ?? '';
    $attrs = mp_merge_named_values($attrs, ['trade-ean'=>$info['barcodes'] ?? []]);
    $attrs = mp_merge_named_values($attrs, mp_labelled_product_fields($description));
    foreach (['tnved' => 'ТН ВЭД ЕАЭС', 'okpd2' => 'ОКПД 2'] as $key => $label) {
      $attrs = mp_merge_named_values($attrs, [$label => $card[$key] ?? $info[$key] ?? []]);
    }
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($info));
    $explicit = mp_ozon_explicit_attributes($card);
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes(['attributes'=>$explicit]+$card));
    $attrs = mp_merge_named_values($attrs,avito_part_payload_attributes('ozon',$card));
    $facts = mp_product_facts($attrs, mp_ozon_classifications($explicit), array_merge(mp_structured_documents($info), mp_structured_documents($card), $documents[$id] ?? []));
    if ($defaults=mp_ozon_default_codes($card)) $facts['ozon_default_codes']=$defaults;
    mp_ozon_add_marking($facts,$marking[$id] ?? []);
    if (isset($card['attributes'])) $facts['ozon_attributes_parsed']=true;
    $payloads = ['listing' => ['url' => $offer['url'], 'item' => $offer['listing_payload'] ?? []]];
    if (array_key_exists('payload', $offer)) $payloads['offer'] = $info;
    if ($card) $payloads['attributes'] = $card;
    if ($documentsComplete) $payloads['certificates'] = $documentPayloads[$id] ?? [];
    elseif (!empty($documentPayloads[$id])) $payloads['certificates_partial'] = $documentPayloads[$id];
    $images=array_merge((array)($card['primary_image']??[]),(array)($info['primary_image']??[]),
      (array)($card['images']??[]),(array)($info['images']??[]));
    $title=trim((string)($card['name']??'')) ?: ($info['name']??'');
    yield [(string)$sku, $description, $attrs, $images,
      (string)$title, (string)($card['category_name']??$info['category_name']??''), $offer['url'],
      (string)($facts['attributes']['Бренд'][0] ?? $info['brand'] ?? ''), $id, '', $facts, $documentsComplete, array_key_exists('payload', $offer) && !empty($detailsRow['complete']), $payloads];
  }
  return $listingComplete;
}

function mp_ymarket_content(array $cfg, array &$errors): Generator {
  $business = mp_ymarket_scope($cfg);
  $base = rtrim(cfg('ymarket_api') ?: 'https://api.partner.market.yandex.ru', '/');
  $headers = ['Api-Key: ' . $cfg['ymarket_token']];
  $rows = new MpImportRows();
  $cards = $duplicates = $needed = [];
  $complete = true;
  try {
    foreach (mp_ymarket_pages($cfg, 'offer-cards', 'offerCards') as $card) {
      $sku = trim((string)($card['offerId'] ?? ''));
      if (isset($cards[$sku])) { $duplicates[$sku]=true; continue; }
      if ($sku === '') { $complete=false; continue; }
      $cards[$sku] = $rows->append($card);
      foreach ($card['parameterValues'] ?? [] as $param) {
        $field=(int)($param['parameterId'] ?? 0);
        if (!$field) continue;
        $needed[$field] ??= [];
        if (!isset($param['value']) && !empty($param['valueId'])) $needed[$field][(int)$param['valueId']]=true;
      }
    }
  } catch (RuntimeException $error) {
    $complete = false;
    $errors[] = 'Яндекс Маркет · характеристики · POST /v2/businesses/{businessId}/offer-cards · ' . $error->getMessage();
  }
  $mappings = $numbers = [];
  try {
    foreach (mp_ymarket_pages($cfg, 'offer-mappings', 'offerMappings') as $row) {
      $sku = trim((string)($row['offer']['offerId'] ?? ''));
      if ($sku === '') { $complete=false; continue; }
      if (isset($mappings[$sku])) { $duplicates[$sku]=true; continue; }
      $mappings[$sku] = $rows->append($row);
      foreach ($row['offer']['certificates'] ?? [] as $number) {
        $number = mp_fact_text($number);
        if ($number !== '') $numbers[$number] = $number;
      }
    }
  } catch (RuntimeException $error) {
    $complete = false;
    $errors[] = 'Яндекс Маркет · ассортимент · POST /v2/businesses/{businessId}/offer-mappings · ' . $error->getMessage();
  }
  if ($duplicates) {
    $complete = false;
    $errors[]='Яндекс Маркет · на разных страницах повторились предложения. Пропущено: '.count($duplicates).'.';
    $cards=array_diff_key($cards,$duplicates);
    $mappings=array_diff_key($mappings,$duplicates);
  }
  $onlyCards = array_diff_key($cards, $mappings);
  if ($onlyCards) $errors[] = 'Яндекс Маркет · предложений есть только в ответе с характеристиками: ' . count($onlyCards) . '. Карточки сохранены с признаком неполных данных.';
  $registry = mp_ymarket_documents($base,$headers,$business,$numbers,$errors);
  $parameters = [];
  $lookupAllowed = true;
  foreach ($mappings + array_fill_keys(array_keys($onlyCards),null) as $sku => $offset) {
    $sku = (string)$sku;
    $row = $offset !== null ? $rows->read($offset) : [];
    $offer = $row['offer'] ?? [];
    $card = isset($cards[$sku]) ? $rows->read($cards[$sku]) : [];
    $mapping = ($row['mapping'] ?? []) + (array)($card['mapping'] ?? []);
    $marketSku = mp_external_id($mapping['marketSku'] ?? '');
    $lead = (string)($mapping['marketSkuName'] ?? $offer['name'] ?? '');
    $link = $marketSku ? mp_ymarket_card_url($marketSku, $lead) : '';
    $category = (int)($mapping['marketCategoryId'] ?? $offer['marketCategoryId'] ?? 0);
    if ($lookupAllowed && $category && !empty($card['parameterValues']) && !isset($parameters[$category])) {
      try { $parameters[$category] = mp_ymarket_parameters($base, $headers, $category,$needed); }
      catch (RuntimeException $error) {
        $parameters[$category] = [];
        if (in_array($error->getCode(),[401,403,420,429],true)) $lookupAllowed = false;
        $errors[] = 'Яндекс Маркет · POST /v2/category/{categoryId}/parameters · ' . $error->getMessage().' (категория '.$category.')';
      }
    }
    [$attrs, $codes, $docs] = mp_ymarket_card_facts($offer, $card, $parameters[$category] ?? []);
    $attrs = mp_merge_named_values($attrs, mp_labelled_product_fields((string)($offer['description'] ?? '')));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($offer));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($card));
    $attrs = mp_merge_named_values($attrs,avito_part_payload_attributes('ymarket',$offer));
    $payloads = ['listing' => ['url' => $link]];
    if ($row) $payloads['offer_mapping'] = $row;
    if ($card) $payloads['card'] = $card;
    $documentsComplete = $complete && $row && is_array($offer['certificates'] ?? null);
    $attachments = [];
    $docs = mp_merge_documents($docs, array_merge(mp_structured_documents($offer), mp_structured_documents($card)));
    foreach ($docs as &$document) {
      $number = $document['number'];
      $matches = $registry[$number] ?? [];
      if (count($matches) === 1 && ($verified = mp_ymarket_verified_document($matches[0]))) {
        $attachments[] = $matches[0];
        $document = $verified;
      } elseif (($document['status'] ?? '') === 'listed' || count($matches)>1) {
        $documentsComplete = false;
        $document['status'] = count($matches)>1 ? 'ymarket:ambiguous' : 'ymarket:unknown';
      }
    }
    unset($document);
    if ($documentsComplete) $payloads['certificates'] = $attachments;
    elseif ($attachments) $payloads['certificates_partial'] = $attachments;

    yield [$sku, $offer['description'] ?? '', $attrs, (array)($offer['pictures'] ?? []), $offer['name'] ?? $lead,
      $mapping['marketCategoryName'] ?? '', $link, $offer['vendor'] ?? '', mp_ymarket_offer_id($business, $sku),
      '', mp_product_facts($attrs, $codes, $docs),
      $documentsComplete, $complete && $row && $card && (empty($card['parameterValues']) || !empty($parameters[$category])), $payloads];
  }
  return $complete && !$onlyCards;
}

/** Only refresh fields still equal to the last imported value. Untracked existing content is manual. */
function mp_refresh_field(array &$owners, string $field, string $market, string $current, string $incoming): bool {
  if ($incoming === '') return false;
  $priority = ['wb'=>3,'ozon'=>2,'ymarket'=>1];
  $owner = $owners[$field] ?? null;
  if (!$owner && trim($current) !== '') return false;
  if ($owner && (($priority[$owner[0]] ?? 0) > ($priority[$market] ?? 0)
      || $owner[1] !== hash('sha256',$current))) return false;
  $owners[$field] = [$market,hash('sha256',$incoming)];
  return $current !== $incoming;
}

function mp_photo_inputs(array $items): array {
  $urls=[];
  foreach ($items as $item) {
    $url=is_array($item) ? ($item['url'] ?? $item['image'] ?? $item['src'] ?? '') : $item;
    if (mp_photo_url_ok($url)) { $key=implode(':',mp_photo_identity($url)); $urls[$key]??=$url; }
  }
  return array_values($urls);
}

function mp_import_gallery(int $id): array {
  return q_all('SELECT ph.id,ph.file,ph.ext,ph.orig_name,pp.sort,pp.alt FROM product_photos pp
    JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=? ORDER BY pp.sort, ph.id',[$id]);
}

/** Only a WB image belonging to this exact nmID is managed by WB. */
function mp_wb_gallery_slot(string $url,string $nm): string {
  if (!preg_match('~(?:^|\.)(?:wbbasket\.ru|wb\.ru|wbcontent\.net|wb-basket\.ru)$~iD',(string)parse_url($url,PHP_URL_HOST))) return '';
  [$provider,$key]=mp_photo_identity($url);
  return $provider==='wb' && str_starts_with($key,$nm.'/') ? $key : '';
}

function mp_wb_gallery_rows(array $gallery,string $nm): array {
  $rows=[];
  foreach ($gallery as $ph) {
    if ($ph['ext']!=='cdn' || !($slot=mp_wb_gallery_slot($ph['file'],$nm))) continue;
    $rows[$slot]=$ph;
  }
  return $rows;
}

/** Preserve the order of other sellers and manual images. Historical versions
 * reference photo IDs, so a changed URL receives a new ID, never an UPDATE. */
function mp_wb_gallery_swap(int $id,array $gallery,array $before,array $target,array &$owners): bool {
  if ($before===$target) return false;
  $position=0; $i=0;
  foreach ($gallery as $ph) {
    if (!in_array($ph['id'],$before,true)) {
      if ((int)$ph['sort']!==$position) q('UPDATE product_photos SET sort=? WHERE product_id=? AND photo_id=?',[$position,$id,$ph['id']]);
      $position++;
      continue;
    }
    if (!in_array($ph['id'],$target,true)) q('DELETE FROM product_photos WHERE product_id=? AND photo_id=?',[$id,$ph['id']]);
    $i++;
    $end=$i===count($before) ? count($target) : min($i,count($target));
    for ($n=$i-1;$n<$end;$n++) {
      q("INSERT INTO product_photos(product_id,photo_id,sort,alt) VALUES (?,?,?,'')
        ON CONFLICT(product_id,photo_id) DO UPDATE SET sort=excluded.sort",[$id,$target[$n],$position++]);
    }
  }
  $owners['wb_gallery']=['wb',hash('sha256',json_encode($target))];
  return true;
}

/** Build a replacement only for a complete response. WB can reuse the
 * exact same CDN path for a different image at the same numbered position. */
function mp_wb_gallery_refresh(int $id,string $nm,array $gallery,array $old,array $urls,array $card,string $previousAt,array &$owners): string {
  $before=array_column($old,'id');
  if (isset($owners['wb_gallery']) && $owners['wb_gallery'][1]!==hash('sha256',json_encode($before))) return '';
  foreach ($old as $ph) if (trim((string)$ph['alt'])!=='') return '';
  $key='mp_wb_gallery.'.$id;
  $at=is_string($card['updatedAt']??null)?$card['updatedAt']:'';
  $revision=hash('sha256',json_encode([shop_id('mp'),$nm,$at,$urls]));
  $prior=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[$key]),true);
  if ($prior) {
    if ($prior['revision']===$revision && $prior['before']===$before) return '';
    mp_wb_gallery_discard($prior);
  }
  $target=$check=[];
  foreach ($urls as $url) {
    $current=$old[mp_wb_gallery_slot($url,$nm)]??null;
    $same=$current && preg_replace('~\?avtom_wb=[0-9a-f]{16}$~D','',$current['file'])===$url;
    if ($same && $at!=='' && $previousAt!=='' && $at!==$previousAt && !strpbrk($url,'?#') && strlen($url)<=2020) {
      $url.='?avtom_wb='.substr($revision,0,16);
      $same=$current['file']===$url;
    }
    if ($same) { $target[]=$current['id']; continue; }
    $target[]=$check[]=q_ins('photos',['file'=>$url,'ext'=>'cdn','orig_name'=>basename(parse_url($url,PHP_URL_PATH)),'created_at'=>now()]);
  }
  if ($check && cfg('mp_auto_fingerprint',true)) {
    // Fingerprints are collected outside this transaction by the same bounded
    // worker as regular photos. Never expose an unverified replacement.
    setting_save($key,['shop'=>shop_id('mp')]+compact('id','nm','before','target','check','revision'));
    return 'queued';
  }
  return mp_wb_gallery_swap($id,$gallery,$before,$target,$owners) ? 'changed' : '';
}

/** Only private staging rows can be discarded. Old gallery photos may be in a version or another product. */
function mp_wb_gallery_discard(array $plan): void {
  $key='mp_wb_gallery.'.$plan['id'];
  q('DELETE FROM settings WHERE key=?',[$key]);
  unset($GLOBALS['avtom_settings_cache'][$key]);
  $discard=implode(',',array_map('intval',$plan['check']));
  if ($discard!=='') q("DELETE FROM photos WHERE id IN ($discard) AND ext='cdn'
    AND id NOT IN (SELECT photo_id FROM product_photos WHERE photo_id IN ($discard))");
}

function mp_wb_gallery_finish(string $key,string $value): void {
  $plan=json_decode($value,true,512,JSON_THROW_ON_ERROR);
  $id=(int)$plan['id'];
  $db=db();
  $db->exec('BEGIN IMMEDIATE');
  try {
    if (q_val('SELECT value FROM settings WHERE key=?',[$key])!==$value) { $db->exec('ROLLBACK'); return; }
    $gallery=mp_import_gallery($id);
    $old=mp_wb_gallery_rows($gallery,$plan['nm']);
    $valid=array_column($old,'id')===$plan['before'] && !draft_get('product',$id)
      && q_val("SELECT 1 FROM mp_product_ids WHERE market='wb' AND product_id=? AND shop_id=? AND external_id=? AND retired=0",
        [$id,$plan['shop'],$plan['nm']]);
    foreach ($old as $ph) if (trim((string)$ph['alt'])!=='') $valid=false;
    if ($valid) {
      $sigs=gallery_fingerprints([...$plan['before'],...$plan['check']]);
      foreach ($plan['check'] as $pendingId) if (empty($sigs[$pendingId])) { $db->exec('ROLLBACK'); return; }
      $target=$plan['target'];
      foreach (q_all('SELECT id,file FROM photos WHERE id IN ('.implode(',',array_map('intval',$plan['check'])).')') as $ph) {
        $prior=$old[mp_wb_gallery_slot($ph['file'],$plan['nm'])]??null;
        if ($prior && str_contains($ph['file'],'?avtom_wb=') && ($sigs[$prior['id']]??'')===$sigs[$ph['id']]) {
          $target[array_search($ph['id'],$target,true)]=$prior['id'];
        }
      }
      $stamp=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',['mp_import_stamp.'.$id]),true)?:[];
      $plan['check']=array_diff($plan['check'],$target);
      $owners=$stamp['fields']??[];
      if (mp_wb_gallery_swap($id,$gallery,$plan['before'],$target,$owners)) {
        q('UPDATE products SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('product',$id,product_snapshot($id),'publish','Обновлены фотографии Wildberries');
        setting_save('mp_import_stamp.'.$id,['fields'=>$owners,'source'=>'WB','updated'=>now()]+$stamp);
        avito_touch();
      }
    }
    mp_wb_gallery_discard($plan);
    $db->exec('COMMIT');
  } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}

/** Old imports predate per-field hashes. Recover ownership only from the
 * original system publication of the very same WB listing, never from a
 * later user revision or a coincidental match on description. */
function mp_wb_initial_product(int $id,string $nmId,array $stamp): array {
  if (empty($stamp['created'])) return [];
  $json=q_val("SELECT data FROM versions WHERE entity='product' AND entity_id=? AND created_at=?
    AND note='Фото и данные с маркетплейса' AND action='publish' AND user_id IS NULL ORDER BY id LIMIT 1",
    [(string)$id,$stamp['created']]);
  $first=json_decode((string)$json,true);
  return is_array($first) && mp_link_key('wb',draft_links($first)['wb']??'')==='listing:'.$nmId ? $first : [];
}

/** Called under the import write lock with a verified WB listing. A delayed
 * change may be retried even after its new offer_code is already recorded. */
function mp_wb_reconcile_sku(array $prior,string $sku,array $card,array &$stamp,bool $draft,
    bool $complete,?MpImportGuard $guard,?array &$first): array {
  $id=(int)$prior['product_id'];
  $nm=$prior['external_id'];
  $old=$prior['site_sku'];
  $none=[false,''];
  if ($old===$sku) { unset($stamp['wb_sku_pending']); return $none; }
  if ($sku==='' || mp_external_id($card['nmID']??'')!==$nm || trim((string)($card['vendorCode']??''))!==$sku) return $none;
  if (!mp_wb_sku_matches($prior,$sku,$card,$stamp['wb_sku_pending']??[])) {
    $first??=mp_wb_initial_product($id,$nm,$stamp);
    if (($first['sku']??null)!==$old || !empty($stamp['wb_sku_synced'])) return $none;
  }
  if (!$complete) throw new DomainException('Неполный ответ WB. Обновление артикула отложено до повторного импорта.');
  $problem=$draft ? 'Есть черновик. Завершите правки и повторите импорт WB.' : mp_wb_sku_problem($sku);
  // Keep the existing pending nmID and retry this field on the next complete import.
  if (!$problem && function_exists('product_package_active') && product_package_active($id))
    $problem='Артикул участвует в складской сборке. Измените состав в «Остатки → Комплекты» и повторите полный импорт WB.';
  if (!$problem && !($guard??new MpImportGuard())->uniqueWbCorrection($id,$sku))
    $problem='Артикул уже встречается в каталоге, другом магазине или файле WB. Проверьте обе карточки.';
  if ($problem) {
    $stamp['wb_sku_pending']=[(int)$prior['shop_id'],$nm,$old];
    return [false,$problem];
  }
  if (q('UPDATE products SET sku=?,sku_norm=? WHERE id=? AND sku=? COLLATE BINARY',[$sku,norm_code($sku),$id,$old])->rowCount()!==1)
    throw new DomainException('Артикул изменился во время импорта. Повторите проверку.');
  mp_wb_remember_sku($id,$nm,$old);
  unset($stamp['wb_sku_pending']);
  $stamp['wb_sku_synced']=true;
  return [true,''];
}

function mp_fill_card(&$id, $sku, $title, $category, $code, $link, $description, $attrs, $urls, $brand, $externalId, $restoreDeleted, string $taxonomy = '', ?array $facts = null, bool $documentsComplete = true, bool $attributesComplete = true, array $payloads = [], ?array $rename = null, ?MpCrossShop $cross = null, ?MpImportGuard $guard = null, bool $completeBatch = true) {
  if ($code==='wb' && isset($payloads['card'])) {
    $raw=$payloads['card'];
    if (mp_external_id($raw['nmID']??'')!==$externalId || $externalId==='')
      throw new DomainException('Номер WB не соответствует привязке.');
    $vendor=$raw['vendorCode']??'';
    if ((!is_string($vendor) && !is_int($vendor)) || trim((string)$vendor)!==$sku)
      throw new DomainException('Артикул не соответствует данным WB.');
    if (!$id && $sku!=='' && ($problem=mp_wb_sku_problem($sku))) throw new DomainException($problem);
  }
  $urls = mp_photo_inputs((array)$urls);
  $title = mp_card_text($title);
  if (!$id && !mp_is_auto_part($title,$category,$taxonomy,(string)$description)) return ['excluded'];
  if (!$id && (!$urls || $title === '' || $sku === '')) return ['incomplete'];
  $changes = [];
  $db = db();
  // Acquire the SQLite write lock before resolving the card. The image worker writes in parallel.
  $db->exec('BEGIN IMMEDIATE');
  try {
      if ($rename) mp_apply_ymarket_rename($rename, $externalId, $sku);
      $gtins=mp_verified_gtins(mp_fact_values($attrs['trade-ean'] ?? []));
      $resolved = mp_resolve_product($code,$externalId,$sku,$link,$gtins,$cross);
      if ($guard) $resolved=$guard->check($resolved,$code,$externalId,$sku,$link,$gtins,$restoreDeleted,true);
      if ($resolved['id'] !== $id || ($resolved['deleted'] && !$restoreDeleted)) {
        throw new DomainException('Привязка изменилась. Повторите импорт.');
      }
      if (!$id) {
        $primary = catalog_group_code($category ?: $title);
        if ($primary==='other') $primary=catalog_group_code($title);
        if ($category === '') {
          $category = catalog_primary_definitions()[$primary][0] ?? 'Другие запчасти';
          $catSlug = 'mp-' . $primary;
        } else {
          $catSlug = slugify($category);
        }
        q('INSERT OR IGNORE INTO categories(slug,name) VALUES (?,?)', [$catSlug, $category ?: 'Товары маркетплейсов']);
        $categoryId = q_val('SELECT id FROM categories WHERE slug=?',[$catSlug]);
        if ($categoryId && !setting_raw('category_parent.'.$categoryId)) setting_save('category_parent.'.$categoryId,$primary);
        $id = q_ins('products', ['sku'=>$sku, 'sku_norm'=>norm_code($sku), 'name'=>$title,
          'slug'=>substr(slugify($title),0,100) . '-' . substr(hash('sha256',$sku),0,14),
          'category_id'=>$categoryId,
          'published'=>1, 'published_at'=>now(), 'created_at'=>now(), 'updated_at'=>now(),
          'sort'=>(int)q_val('SELECT MAX(sort) FROM products')+1]);
        $changes[] = 'created';
      }
      $draft=draft_get('product',$id);
      $stamp = (array)json_decode((string)q_val('SELECT value FROM settings WHERE key=?',['mp_import_stamp.'.$id]),true);
      if (!empty($resolved['restored_from'])) $stamp['restored_from']=$resolved['restored_from'];
      $owners = $stamp['fields'] ?? [];
      $previousLink = $code === 'ozon' ? q_val("SELECT payload FROM mp_product_payloads WHERE product_id=? AND market='ozon' AND external_id=? AND section='listing'", [$id, $externalId]) : null;
      $priorImported = $previousLink ? (json_decode($previousLink, true)['url'] ?? '') : '';
      if ($priorImported !== '' && isset($payloads['listing']) && $link === '') {
        $payloads['listing']['url'] = $priorImported;
      }
      // A title can change on the marketplace while a draft or a manual site
      // name is protected. Invalidate the export in that case as well. Reuse
      // the identity read, without creating versions for unchanged snapshots.
      [$columns,$joins]=mp_source_card_sql($code==='wb' && !$attributesComplete);
      if ($code==='wb') $columns.=",json_extract(a.payload,'$.updatedAt') AS wb_updated_at,p.name AS site_name,p.description AS site_description";
      $prior=$externalId!=='' ? q_one("SELECT i.offer_code,i.market,i.external_id,i.product_id,i.shop_id,i.retired,p.sku AS site_sku,$columns
        FROM mp_product_ids i LEFT JOIN products p ON p.id=i.product_id
        LEFT JOIN mp_product_content c ON c.product_id=i.product_id
          AND c.market=i.market AND c.external_id=i.external_id $joins
        WHERE i.market=? AND i.external_id=?",[$code,$externalId]) : null;
      $previousOffer=$prior['offer_code'] ?? null;
      $sameSource=$prior && !(int)$prior['retired'] && (int)$prior['product_id']===$id && (int)$prior['shop_id']===shop_id('mp');
      $wbCard=$payloads['card'] ?? [];
      $fixedSku=false;
      $held='';
      $initial=null;
      $stampBefore=$stamp;
      $evidence=$prior;
      if ($sameSource && $code==='wb' && $wbCard) {
        $lastAt=$prior['wb_updated_at'] ?: ($stamp['wb_last_at'][$externalId]??null);
        if (mp_wb_outdated($wbCard['updatedAt']??null,$lastAt))
          throw new DomainException('Получена устаревшая версия карточки WB. Сохранены более свежие данные.');
        // Preserve the last known time separately when WB omits it. Keep
        // the archived API response verbatim.
        if (empty($wbCard['updatedAt']) && $lastAt) $stamp['wb_last_at']=[$externalId=>$lastAt];
        else unset($stamp['wb_last_at']);
        [$fixedSku,$held]=mp_wb_reconcile_sku($prior,$sku,$wbCard,$stamp,(bool)$draft,$completeBatch,$guard,$initial);
        if (!$draft) foreach (['name'=>$title,'description'=>mp_card_text($description)] as $field=>$incoming) {
          $current=(string)$prior['site_'.$field];
          if (isset($owners[$field]) || $incoming==='' || $current==='' || $current===$incoming) continue;
          $initial??=mp_wb_initial_product($id,$externalId,$stamp);
          if (($initial[$field]??null)===$current) $owners[$field]=['wb',hash('sha256',$current)];
        }
        // A link-only job may already have advanced offer_code. Carry the
        // original fields of this nmID only inside this import transaction.
        if (!$attributesComplete) {
          $saved=json_decode((string)$prior['card_fields'],true,512,JSON_BIGINT_AS_STRING);
          if ((string)($saved[0]??'')===$externalId) $evidence['offer_code']=trim((string)($saved[1]??''));
        }
      }
      $oldSource=$sameSource ? mp_source_card_fields($evidence) : [];
      if ($fixedSku || $rename || ($previousOffer !== null && $previousOffer !== '' && $sku !== '' && $previousOffer !== $sku)) $changes[] = 'rename';
      if (mp_identity_save($id,$code,$externalId,$sku,$link,$restoreDeleted)) $changes[] = 'identity';
      $facts ??= mp_product_facts((array)$attrs);
      if ($sameSource && $code==='wb' && !$attributesComplete && $wbCard
          && mp_external_id($wbCard['nmID'] ?? '')===$externalId) {
        if (!isset($wbCard['title']) && $oldSource['title']!=='') $facts['wb_partial_fields']['title']=$oldSource['title'];
        if (!isset($wbCard['characteristics']) && $oldSource['wb_oem_fields']
            && !array_intersect_key($wbCard,array_flip(['oem','oemNumber','originalPartNumber']))) {
          $facts['wb_partial_fields']['wb_oem_fields']=$oldSource['wb_oem_fields'];
        }
      }
      $sourceTitleChanged=isset($oldSource['title'])
        && (isset($payloads['card']) || isset($payloads['attributes']) || isset($payloads['offer']))
        && $oldSource['title']!==($facts['wb_partial_fields']['title'] ?? trim(preg_replace('~\s+~u',' ',$title)));
      if (mp_save_product_facts($id, $code, $externalId, $facts, $documentsComplete, $attributesComplete) || $sourceTitleChanged) $changes[] = 'facts';
      $pending = $code === 'wb' ? [] : mp_pending_card_sections($code, $externalId);
      if (array_key_exists('certificates', $payloads)) unset($pending['certificates_partial']);
      mp_save_product_payloads($id, $code, $externalId, $payloads + $pending);
      if ($pending) q('DELETE FROM mp_pending_cards WHERE market=? AND external_id=?', [$code, mp_pending_key($externalId)]);
        $currentLink = mp_product_link($id, $code);
        if ($link !== '' && ($currentLink === '' || ($priorImported !== '' && $currentLink === $priorImported && $link !== $currentLink))) {
          if ($reason = mp_link_conflict($id,$code,$link)) throw new DomainException($reason);
          mp_link_set($id,$code,$link);
          if ($draft && (empty(draft_links($draft)[$code]) || (draft_links($draft)[$code] ?? '') === $currentLink)) {
            $draft['links']=draft_links($draft);
            $draft['links'][$code]=$link;
            if ($code === 'ozon') $draft['ozon_url'] = $link;
            draft_save('product',$id,$draft);
          }
          $changes[] = 'links';
        }
      if (!$draft) {
        $current=q_one('SELECT p.name,p.description,b.name AS brand FROM products p LEFT JOIN brands b ON b.id=p.brand_id WHERE p.id=?',[$id]);
        $created=in_array('created',$changes,true);
        if (mp_refresh_field($owners,'name',$code,$created ? '' : (string)$current['name'],$title) && !$created) {
          q('UPDATE products SET name=? WHERE id=?',[$title,$id]);
          $changes[]='title';
        }
        $brand=mp_card_text($brand);
        if ($brand!=='' && mb_strlen($brand)<=100 && ($slug=slugify($brand))
            && (!function_exists('product_package_active') || !product_package_active((int)$id))
            && mp_refresh_field($owners,'brand',$code,(string)$current['brand'],$brand)) {
          q('INSERT OR IGNORE INTO brands(slug,name) VALUES (?,?)',[$slug,$brand]);
          q('UPDATE products SET brand_id=(SELECT id FROM brands WHERE slug=?) WHERE id=?',[$slug,$id]);
          $changes[]='brand';
        }
        $description = mp_card_text($description);
        if (mp_refresh_field($owners,'description',$code,(string)$current['description'],$description)) {
          q('UPDATE products SET description=? WHERE id=?',[$description,$id]);
          $changes[]='description';
        }
      }
      // A renamed WB characteristic must not leave its old value as a local
      // OEM fallback. Only retire untouched copies from a complete, matching
      // WB response. Manual values, drafts and unrelated stores stay intact.
      $replaceOem=$sameSource && $code==='wb' && !$draft && $attributesComplete
        && mp_external_id($wbCard['nmID'] ?? '')===$externalId && $externalId!==''
        && is_array($wbCard['characteristics'] ?? null) && array_is_list($wbCard['characteristics']);
      if ($replaceOem) foreach ($wbCard['characteristics'] as $field) {
        if (!is_string($field['name'] ?? null) || trim($field['name'])==='' || (!isset($field['value']) && !isset($field['values']))) {
          $replaceOem=false;
          break;
        }
      }
      $known=$byCode=$oldOem=[];
      foreach (q_all('SELECT a.id,a.name,a.code,a.type,pa.value_text,pa.value_num FROM attributes a
          LEFT JOIN product_attrs pa ON pa.attribute_id=a.id AND pa.product_id=? ORDER BY a.id',[$id]) as $a) {
        $known[mb_strtolower(trim($a['name']))] ??= $a;
        $byCode[$a['code']]=$a;
        if ($replaceOem && $a['value_text']!==null && avito_oem_kind($a['name'])===1
            && ($owners['attr.'.$a['id']] ?? null)===['wb',hash('sha256',$a['value_text'])]) $oldOem[$a['id']]=true;
      }
      foreach ($attrs as $name => $raw) {
        $name = trim(strip_tags((string)$name)); $key = mb_strtolower($name); $value = implode(', ', mp_fact_values($raw));
        if ($value!=='' && isset($known[$key])) unset($oldOem[$known[$key]['id']]);
        if ($key === '' || $value === '' || mb_strlen($name)>200 || mb_strlen($value)>2000) continue;
        $tradeCode=product_trade_code_group(['code'=>$name,'name'=>$name]);
        // Regulatory values stay separated by source until validated for the export.
        if (mp_regulatory_kind($name) !== '' || in_array($tradeCode, ['trade-tnved', 'trade-okpd2'], true)
            || str_contains($name, ' · характеристика №') || str_starts_with($name, 'Ozon · по умолчанию:')) continue;
        $canonical=$tradeCode ?? (isset(PRODUCT_DIMENSIONS[$name]) ? $name : null);
        $a=$canonical ? ($byCode[$canonical] ?? null) : ($known[$key] ?? null);
        if (!$a) {
          $attributeCode = 'mp_' . substr(hash('sha256',$key),0,20);
          $aid = q_ins('attributes',['code'=>$attributeCode,'name'=>$name,'type'=>'text','filter'=>0,'sort'=>1000]);
          $known[$key] = $a = ['id'=>$aid,'type'=>'text','code'=>$attributeCode];
        }
        $sourceKey='wb_attribute.'.$a['id'];
        if (!setting_raw($sourceKey)) setting_save($sourceKey,true);
        $num = null;
        if ($a['type']==='number') {
          $normalized = str_replace(',', '.', $value);
          if (!is_numeric($normalized)) continue;
          $num = (float)$normalized;
        }
        $old = (string)($a['value_num'] ?? $a['value_text'] ?? '');
        if ((!$draft || $old==='') && mp_refresh_field($owners,'attr.'.$a['id'],$code,$old,(string)($num ?? $value))) {
          q('INSERT INTO product_attrs (product_id,attribute_id,value_text,value_num) VALUES (?,?,?,?)
            ON CONFLICT(product_id,attribute_id) DO UPDATE SET value_text=excluded.value_text,value_num=excluded.value_num',
            [$id,$a['id'],$num === null ? $value : null,$num]);
          $changes['attrs'] = 'attrs';
        }
        if ($draft && $old==='' && !array_key_exists($a['code'],$draft['attrs'] ?? [])) {
          $draft['attrs'][$a['code']]=$num ?? $value;
          $draftFilled=true;
        }
      }
      foreach ($oldOem as $aid=>$_) {
        q('DELETE FROM product_attrs WHERE product_id=? AND attribute_id=?',[$id,$aid]);
        unset($owners['attr.'.$aid]);
        $changes['attrs']='attrs';
      }
      if (!empty($draftFilled)) draft_save('product',$id,$draft);
      $gallery=mp_import_gallery($id);
      $photosQueued=false;
      if ($code==='wb' && $sameSource && $externalId!=='' && $wbCard) {
        // A partial answer or a draft must not consume the revision needed
        // to recheck images with unchanged CDN addresses on the next pass.
        $photoAt=$stamp['wb_photo_at'][$externalId]??$lastAt??'';
        if ($photoAt && !empty($wbCard['updatedAt']) && $photoAt!==$wbCard['updatedAt'])
          $stamp['wb_photo_at']=[$externalId=>$photoAt];
      }
      if ($code==='wb' && $sameSource && $externalId!=='' && $urls) {
        $old=mp_wb_gallery_rows($gallery,$externalId);
        $complete=$completeBatch && !$draft && (!isset($wbCard['nmID']) || mp_external_id($wbCard['nmID'])===$externalId)
          && (!array_key_exists('photos',$wbCard) || (is_array($wbCard['photos']) && array_is_list($wbCard['photos']) && count($wbCard['photos'])===count($urls)));
        foreach ($urls as $url) if (!mp_wb_gallery_slot($url,$externalId)) $complete=false;
        if ($old && $complete) {
          $result=mp_wb_gallery_refresh($id,$externalId,$gallery,$old,$urls,$wbCard,(string)($photoAt??$prior['wb_updated_at']??''),$owners);
          if (!empty($wbCard['updatedAt'])) unset($stamp['wb_photo_at']);
          if ($result==='changed') $changes['photos']='photos';
          $photosQueued=$result==='queued';
        }
        if ($old || !$complete || isset($owners['wb_gallery'])) $urls=[];
      }
      $seen = [];
      foreach ($gallery as $photo) {
        if ($photo['ext'] !== 'cdn') continue;
        [$provider, $key] = mp_photo_identity($photo['file']);
        $seen[$provider][$key] = true;
      }
      $legacy = array_fill_keys(array_column(array_filter($gallery,fn($ph)=>$ph['ext'] !== 'cdn'),'orig_name'),true);
      $seedCover = !$draft && $gallery && preg_match('~^oz-.*\.jpg$~i',$gallery[0]['orig_name'] ?? '');
      $sort = $gallery ? (int)end($gallery)['sort']+1 : 0;
      foreach ($urls as $url) {
        $file = basename(parse_url($url, PHP_URL_PATH));
        [$provider, $key] = mp_photo_identity($url);
        if (isset($seen[$provider][$key]) || ($code === 'wb' && preg_match('~^\d+\.webp$~i',$file) && isset($legacy[$file]))) continue;
        $seen[$provider][$key] = true;
        $ph = q_ins('photos',['file'=>$url,'ext'=>'cdn','orig_name'=>$file,'created_at'=>now()]);
        $position = $seedCover ? (int)$gallery[0]['sort']-1 : $sort++;
        $seedCover = false;
        q_ins('product_photos',['product_id'=>$id,'photo_id'=>$ph,'sort'=>$position,'alt'=>'']);
        $changes['photos']='photos';
      }
      if ($code==='wb' && $urls && isset($changes['photos'])) {
        $owned=mp_wb_gallery_rows(mp_import_gallery($id),$externalId);
        if ($owned) $owners['wb_gallery']=['wb',hash('sha256',json_encode(array_column($owned,'id')))];
      }
      if ($draft && isset($changes['photos']) &&
          array_map('intval',array_column($draft['photos'] ?? [],'id'))===array_map('intval',array_column($gallery,'id'))) {
        $draft['photos']=product_snapshot($id)['photos'];
        draft_save('product',$id,$draft);
      }
      if ($changes) {
        q('UPDATE products SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('product',$id,product_snapshot($id),'publish',$fixedSku ? 'Исправлен артикул по данным Wildberries' : 'Фото и данные с маркетплейса');
        if (in_array('created', $changes, true)) $stamp['created'] = now();
        $stamp['updated'] = now();
        $stamp['source'] = ['wb'=>'WB','ozon'=>'Ozon','ymarket'=>'Яндекс Маркет'][$code];
      }
      if ($changes || $stampBefore!==$stamp || $owners !== ($stamp['fields'] ?? [])) setting_save('mp_import_stamp.'.$id,['fields'=>$owners]+$stamp);
      $db->exec('COMMIT');
      if ($guard && $fixedSku) $guard->wbRenames[]=['id'=>$id,'nmID'=>$externalId,'from'=>$prior['site_sku'],'to'=>$sku];
      if ($guard && $held) $guard->wbHeld[]='WB · №'.$id.' · nmID '.$externalId.' · '.$prior['site_sku'].' → '.$sku.'. '.$held;
      if ($photosQueued) $changes['photos']='photos';
      return array_values($changes);
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {} throw $e; }
}

/** Replay old seller snapshots once, before a new response can replace the archived sections.
 * Keep the original fetch time. A concurrent relink or edit invalidates the pending write. */
function mp_restore_saved_facts(): int {
  $shop=shop_id('mp');
  $key='mp_saved_parser.'.$shop;
  if ((int)setting_raw($key)>=MP_SOURCE_PARSER) return 0;
  $spool=new MpImportRows();
  $count=$updated=0;
  foreach (mp_reparsed_sources(null,$shop) as $row) {
    if (!$row['changed']) continue;
    $data=$row['after'];
    $data['source_parser']=MP_SOURCE_PARSER;
    if ($row['market']==='ozon') $data['ozon_attributes_parsed']=true;
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    if (strlen($json)>2_000_000) throw new DomainException('Результат повторного разбора слишком большой для сохранения.');
    $spool->append([$json,$row['product_id'],$row['market'],$row['external_id'],$row['fetched_at'],$row['original'],$shop]);
    $count++;
  }
  for ($i=0;$i<$count;$i++) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $updated+=q('UPDATE mp_product_content SET payload=?
      WHERE product_id=? AND market=? AND external_id=? AND fetched_at=? AND payload=?
        AND EXISTS(SELECT 1 FROM mp_product_ids i WHERE i.product_id=mp_product_content.product_id
          AND i.market=mp_product_content.market AND i.external_id=mp_product_content.external_id
          AND i.shop_id=? AND i.retired=0)', $spool->read($i===0?0:null))->rowCount();
  }
  if ($count===$updated) setting_save($key,MP_SOURCE_PARSER);
  return $updated;
}

/** Retry missing classifications separately from WB's updatedAt cursor. Read only
 * an exact seller listing. A partial lookup must never become a full catalog import. */
function mp_repair_lookup(array $cfg,array $row,callable $http): array {
  $nm=$row['external_id']; $sku=$row['offer_code']; $market=$row['market'];
  if (mp_external_id($nm)==='' || $sku==='') return [];
  if ($market==='wb' && !empty($cfg['wb_token'])) {
    $base=rtrim(cfg('wb_content_api') ?: 'https://content-api.wildberries.ru','/');
    $response=$http('POST',$base.'/content/v2/get/cards/list',['Authorization: '.$cfg['wb_token']],
      ['settings'=>['cursor'=>['limit'=>10],'filter'=>['textSearch'=>$nm,'withPhoto'=>-1,'allowedCategoriesOnly'=>false]]],12);
    $cards=$response['cards']??[];
    if (($response['cursor']['total']??count($cards))!==count($cards)) return [];
  } elseif ($market==='ozon' && !empty($cfg['ozon_client_id']) && !empty($cfg['ozon_api_key'])) {
    $base=rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru','/');
    $response=$http('POST',$base.'/v4/product/info/attributes',['Client-Id: '.$cfg['ozon_client_id'],'Api-Key: '.$cfg['ozon_api_key']],
      ['filter'=>['offer_id'=>[$sku],'visibility'=>'ALL'],'limit'=>10,'last_id'=>''],12);
    $cards=$response['result']??[];
    if (($response['total']??count($cards))!==count($cards)) return [];
  } else return [];
  $key=$market==='wb'?'nmID':'id';
  $matches=array_filter($cards,static fn($c)=>mp_external_id($c[$key]??null)===$nm);
  if (count($matches)!==1) return [];
  $card=reset($matches);
  if (trim((string)($card[$market==='wb'?'vendorCode':'offer_id']??''))!==$sku) return [];
  $values=[];
  if ($market==='wb') {
    if (mp_wb_outdated($card['updatedAt']??null,$row['updated']??null)) return [];
    foreach ($card['characteristics']??[] as $field) {
      if (!is_array($field)) continue;
      $kind=mp_regulatory_kind(mp_wb_characteristic_name($field));
      if (in_array($kind,['TNVED','OKPD2'],true))
        $values[$kind]=array_merge($values[$kind]??[],mp_fact_values($field['value']??$field['values']??[]));
    }
    foreach (['tnved'=>'TNVED','okpd2'=>'OKPD2'] as $field=>$kind)
      if (isset($card[$field])) $values[$kind]=array_merge($values[$kind]??[],mp_fact_values($card[$field]));
  } else {
    foreach (mp_ozon_explicit_attributes($card) as $field) {
      $kind=[22232=>'TNVED',23541=>'OKPD2'][(int)($field['id']??$field['attribute_id']??0)]??null;
      if ($kind) $values[$kind]=array_merge($values[$kind]??[],mp_fact_values($field['values']??[]));
    }
  }
  $facts=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
  $fill=[];
  foreach ($values as $kind=>$raw) {
    $valid=[];
    foreach (mp_code_values($kind,$raw) as $value) {
      $code=avito_code_value($kind,$value);
      if ($code==='' || $code==='Не требуется') return [];
      $valid[$code]=$code;
    }
    if (!$valid) continue;
    if (count($valid)!==1) return [];
    $code=reset($valid);
    if ($market==='ozon' && in_array($code,$facts['ozon_default_codes'][$kind]??[],true)) continue;
    if (empty($facts['codes'][$kind])) $fill[$kind]=$code;
    else foreach ($facts['codes'][$kind] as $existing)
      if (avito_code_value($kind,(string)$existing)!==$code) return [];
  }
  return $fill;
}

/** Caller holds mp-content.lock. Limit seller requests and rotate past unresolved cards.
 * CAS includes seller credentials, source revision, identity and visibility. */
function mp_repair_missing_codes(array $cfg,?callable $http=null): array {
  $shop=shop_id('mp');
  $key='mp_code_check.'.$shop;
  $last=setting_raw($key)?:[];
  $now=time();
  if (($last['at']??0)>$now-3300) return [];
  $cfgKey=shop_key('mp_api');
  $secret=q_val('SELECT value FROM settings WHERE key=?',[$cfgKey]);
  if (!$secret || json_decode($secret,true)!==setting_raw('mp_api')) return [];
  $protected=(array)setting_global('avito_product_codes');
  foreach (shop_list('avito') as $cabinet=>$_) {
    $protected+=(array)(setting_global(($cabinet?"shop.$cabinet.":'').'avito_online')['codes']??[]);
  }
  $result=['at'=>$now,'checked'=>0,'fixed'=>[],'errors'=>[]];
  foreach (['wb','ozon'] as $market) {
    if ($market==='wb' ? empty($cfg['wb_token']) : (empty($cfg['ozon_api_key'])||empty($cfg['ozon_client_id']))) continue;
    $cursor=(int)($last[$market]??0);
    $rows=q_all("SELECT c.product_id,c.external_id,c.market,c.payload,c.fetched_at,i.offer_code,
        json_extract(a.payload,'$.updatedAt') AS updated
      FROM mp_product_ids i JOIN mp_product_content c ON c.product_id=i.product_id AND c.market=i.market AND c.external_id=i.external_id
      JOIN products p ON p.id=i.product_id AND p.published=1 JOIN categories t ON t.id=p.category_id AND t.published=1
      LEFT JOIN mp_product_payloads a ON a.product_id=c.product_id AND a.market=c.market AND a.external_id=c.external_id AND a.section='card'
      WHERE i.shop_id=? AND i.market=? AND i.retired=0 AND i.product_id>?
       AND (coalesce(json_array_length(c.payload,'$.codes.OKPD2'),0)=0 OR coalesce(json_array_length(c.payload,'$.codes.TNVED'),0)=0)
      ORDER BY i.product_id LIMIT 32",[$shop,$market,$cursor]);
    $missing=mp_missing_ids($market);
    $count=0;
    $sources=mp_product_sources(array_column($rows,'product_id'));
    foreach ($rows as $row) {
      $id=(int)$row['product_id']; $result[$market]=$id;
      if (isset($protected[$id]) || isset($missing[$row['external_id']])) continue;
      $src=$sources[$id]??[];
      $wb=$src['wb']??[];
      if ($market==='ozon' && $wb && empty($wb['missing']) && !empty($wb['codes']['TNVED']) && !empty($wb['codes']['OKPD2'])) continue;
      if ($count>=3) { $result[$market]=$id-1; break; }
      if ($count++ && !$http) usleep(750000);
      $result['checked']++;
      try {
        $fill=mp_repair_lookup($cfg,$row,$http??'mp_http');
        if (!$fill) continue;
        $data=json_decode($row['payload'],true,512,JSON_THROW_ON_ERROR);
        foreach ($fill as $kind=>$code) $data['codes'][$kind]=[$code];
        // Never complete a pair using contradictory sources.
        $src[$market]['codes']=$data['codes'];
        $resolved=avito_codes(['id'=>0,'sku'=>'','_mp_sources'=>$src,'attrs'=>[]]);
        if ($resolved['conflicts'] || array_diff_assoc($fill,$resolved['values'])) continue;
        $data['code_recovery']=['at'=>$now,'values'=>$fill];
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if (strlen($json)>2000000) continue;
        $n=q("UPDATE mp_product_content SET payload=? WHERE product_id=? AND market=? AND external_id=? AND fetched_at=? AND payload=?
          AND EXISTS(SELECT 1 FROM mp_product_ids i JOIN products p ON p.id=i.product_id AND p.published=1
            JOIN categories t ON t.id=p.category_id AND t.published=1
            WHERE i.product_id=mp_product_content.product_id AND i.market=mp_product_content.market
              AND i.external_id=mp_product_content.external_id AND i.offer_code=? AND i.shop_id=? AND i.retired=0)
          AND EXISTS(SELECT 1 FROM settings WHERE key=? AND value=?)",
          [$json,$id,$market,$row['external_id'],$row['fetched_at'],$row['payload'],$row['offer_code'],$shop,$cfgKey,$secret])->rowCount();
        if ($n) $result['fixed'][]=[$id,$market,$fill];
      } catch (Throwable $e) {
        $result['errors'][$market]=(int)$e->getCode();
        if (!in_array($e->getCode(),[401,403,429],true)) log_err('Повторная проверка кодов '.$market.' · '.get_class($e).' · '.$e->getLine());
        break;
      }
    }
    if (count($rows)<32 && ($result[$market]??0)===(int)(end($rows)['product_id']??0)) $result[$market]=0;
  }
  if ($result['fixed']) avito_touch();
  setting_save($key,$result);
  return $result;
}

function mp_import_content(bool $restoreDeleted = false, string $only = '', bool $incremental = false, bool $refreshPrices = true) {
  $lock = fopen(cfg('data_dir') . '/mp-content.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy'];
  try {
    q('CREATE TABLE IF NOT EXISTS mp_excluded_skus (sku TEXT PRIMARY KEY COLLATE NOCASE)');
    $cfg=mp_api_settings();
    $previous = setting_raw('mp_content_last') ?: [];
    $scope = hash('sha256', (string)$cfg['wb_token']);
    $saved = ($previous['wb_cursor']['scope'] ?? null) === $scope ? $previous['wb_cursor'] : [];
    $resume = $only === 'wb' && $incremental ? $saved : [];
    $latest = null;
    $availabilityChanged=false;
    $wbCreated=[];
    $wbStart=time();
    $report=['catalog_import'=>1,'at'=>now(),'status'=>'done','sources'=>[],'errors'=>[],'conflicts'=>[],'excluded_examples'=>[],'unlinked_ozon'=>[],'unlinked_ymarket'=>[],'new_products'=>[]];
    $photoProducts=[];
    $loaders=[];
    // Account mismatch must also block the WB delta's follow-up price refresh.
    if ($only==='' || $only==='ymarket' || $incremental) mp_guard_ymarket_scope($cfg,$report['errors']);
    if ($cfg['wb_token']) $loaders['WB']=function () use ($cfg,$resume,&$latest) { return mp_wb_content($cfg['wb_token'],$resume,$latest); };
    if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) $loaders['Ozon']=function () use ($cfg, &$report) { return mp_ozon_content($cfg, $report['errors']); };
    if ($cfg['ymarket_token'] && $cfg['ymarket_business_id']) $loaders['Яндекс Маркет']=function () use ($cfg, &$report) { return mp_ymarket_content($cfg, $report['errors']); };
    if ($only==='' && (!empty($cfg['ozon_api_key']) xor !empty($cfg['ozon_client_id']))) {
      $report['errors'][]='Ozon · для импорта нужны и ключ API, и Client-Id продавца.';
    }
    if (($only==='' || $only==='ymarket') && (!empty($cfg['ymarket_token']) xor !empty($cfg['ymarket_business_id']))) {
      $report['errors'][]='Яндекс Маркет · для импорта нужны и токен, и числовой ID кабинета.';
    }
    if (!$loaders && !$report['errors']) $report['errors'][]='Заполните ключи в разделе «Маркетплейсы».';
    if ($loaders && $only==='' && !$incremental) {
      try { $report['reparsed']=mp_restore_saved_facts(); }
      catch (Throwable $error) { $report['errors'][]='Проверка сохранённых карточек · '.$error->getMessage(); }
    }
    foreach ($loaders as $source=>$load) {
      $code = ['WB'=>'wb','Ozon'=>'ozon','Яндекс Маркет'=>'ymarket'][$source];
      if ($only!=='' && $only!==$code) continue;
      $stats=['excluded'=>0,'deleted_skipped'=>0,'restored'=>0,'created'=>0,'incomplete'=>0,'matched'=>0,'changed'=>0,'photos'=>0,'title'=>0,'brand'=>0,'description'=>0,'attrs'=>0,'facts'=>0,'rename'=>0,'identity'=>0,'links'=>0,'conflicts'=>0];
      $complete=$wholeMarket=false;
      // Duplicate checks need a complete page set. Spool the bulky API data, keep just the keys in RAM.
      try {
        $spool = new MpImportRows();
        $guard=new MpImportGuard();
        $offers = $externalIds = $renameCards = [];
        $stats['received'] = 0;
        $errorsBeforeLoad = count($report['errors']);
        $complete = true;
        try {
          $cards=$load();
          foreach ($cards as $card) {
            $spool->append($card);
            $guard->observe($card[2],$code==='wb' ? (string)$card[0] : '');
            $stats['received']++;
            $offer = trim((string)$card[0]);
            $externalId = $card[8];
            if ($offer !== '') $offers[mb_strtolower($offer)][$externalId] = true;
            if ($externalId !== '') $externalIds[$externalId] = 1+($externalIds[$externalId]??0);
            if ($code === 'ymarket') $renameCards[] = [2=>['trade-ean'=>$card[2]['trade-ean'] ?? []],6=>$card[6],8=>$externalId];
          }
        }
        catch (Throwable $error) {
          $complete = false;
          $report['errors'][] = $source . ' · импорт прерван: ' . $error->getMessage();
        }
        if (!$stats['received'] && !$resume && $complete && count($report['errors'])===$errorsBeforeLoad) {
          $report['errors'][]=$source.' · API вернул 0 товаров. Проверьте кабинет и доступ к ассортименту.';
        }
        // Independent document and dictionary calls may fail after all catalog IDs were read.
        $wholeMarket = $complete && $cards->getReturn()!==false && count($externalIds)===$stats['received'] && $stats['received']>0;
        unset($cards);
        $cross=null;
        if ($code==='ymarket' && ($cfg['ymarket_match_wb_shop']??'')!=='') {
          if (!$wholeMarket) throw new DomainException('Список предложений Яндекса неполный. Сопоставление с Wildberries отложено.');
          $cross=new MpCrossShop((string)$cfg['ymarket_match_wb_shop'],$renameCards);
        }
        $renames = $code === 'ymarket' && $wholeMarket ? mp_ymarket_renames($cfg['ymarket_business_id'], $renameCards) : [];
        if ($wholeMarket && !$resume) {
          [$comparison,$missing]=mp_compare_source_ids($code,$externalIds,$renames);
          $stats+=$comparison;
        }
        // A returning WB listing can restore the old codes only after the new
        // card passes the identity, timestamp and transaction checks.
        $returning=$wholeMarket && $code==='wb' ? array_intersect_key(mp_missing_ids($code),$externalIds) : [];
        for ($i=0; $i<$stats['received']; $i++) {
          if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
          $card = $spool->read($i===0 ? 0 : null);
          [$sku,$desc,$attrs,$urls,$title,$category,$link,$brand,$externalId,$taxonomy] = $card;
          $sku = trim((string)$sku);
          if ($sku === '' && ($code!=='wb' || $externalId==='')) { $stats['incomplete']++; continue; }
          try {
            if (($code!=='wb' && count($offers[mb_strtolower($sku)] ?? []) > 1) || ($externalIds[$externalId] ?? 0) > 1) {
              throw new DomainException('Площадка вернула неоднозначную пару артикула и ID.');
            }
            $rename = $renames[$externalId] ?? null;
            $cross?->refresh();
            $gtins=mp_verified_gtins(mp_fact_values($attrs['trade-ean'] ?? []));
            $matched = $rename ? ['id' => $rename['product_id'], 'deleted' => false] : mp_resolve_product($code,$externalId,$sku,$link,$gtins,$cross);
            $id = $matched['id'];
            if ($code==='wb' && !$id && count($offers[mb_strtolower($sku)] ?? [])>1) throw new DomainException('Несколько новых nmID с одним артикулом продавца. Укажите точные ссылки в карточках сайта; спорные товары не создаются.');
            $deleted = $matched['deleted'] || (!$id && q_val('SELECT 1 FROM mp_excluded_skus WHERE sku=?',[$sku]));
            if ($deleted && !$restoreDeleted) { $stats['deleted_skipped']++; continue; }
            if (!$id && $externalId === '') throw new DomainException('API не вернул ID карточки. Товар не создан.');
            // A restored sibling is an existing card even when the store
            // disallows creation from Ozon or Yandex.
            if ($matched['deleted'] || (!$id && ($code==='wb' || !empty($cfg['create_other'])))) {
              $matched=$guard->check($matched,$code,$externalId,$sku,$link,$gtins,$restoreDeleted);
              if ($matched['deleted'] && !$restoreDeleted) { $stats['deleted_skipped']++; continue; }
              $id=$matched['id'];
            }
            if (!$id && $code!=='wb' && empty($cfg['create_other'])) {
              mp_save_pending_card($code, $externalId, $sku, $card[13] ?? []);
              $report['unlinked_'.$code][]=['sku'=>$sku,'name'=>$title,'url'=>$link,'external_id'=>mp_pending_key($externalId)];
              continue;
            }
            if ($id && $cross && !$rename && ($review=$cross->review((int)$id,$sku,$card[10]??[],(string)($card[4]??'')))
                && !q_val("SELECT 1 FROM mp_product_ids WHERE market='ymarket' AND shop_id=? AND product_id=? AND external_id=? AND retired=0",[shop_id('mp'),$id,$externalId])) {
              // Do not attach a competing classification to a working card. Keep
              // candidate numbers in the diagnostics until the source is checked.
              mp_save_pending_card('ymarket',$externalId,$sku,$card[13]??[]);
              $report['ymarket_review'][]=$review;
              $stats['conflicts']++;
              continue;
            }
            if ($id) $stats['matched']++;
            if ($code==='ymarket' && $link==='') $stats['unmapped']=($stats['unmapped'] ?? 0)+1;
            $changes = mp_fill_card($id, $sku, $title, $category, $code, $link, $desc, $attrs, $urls, $brand, $externalId,
              $restoreDeleted, $taxonomy, $card[10] ?? null, $card[11] ?? true, $card[12] ?? true, $card[13] ?? [], $rename, $cross, $guard, $wholeMarket);
            if ($id) unset($returning[$externalId]);
            if (in_array('photos',$changes,true)) $photoProducts[(int)$id]=true;
            if (in_array('excluded',$changes,true)) {
              $label=$category ?: 'Без категории';
              $report['excluded_examples'][$source][$label] ??= ['count'=>0,'example'=>$title];
              $report['excluded_examples'][$source][$label]['count']++;
            }
            if ($changes && !in_array($changes[0], ['incomplete','excluded'], true)) $stats['changed']++;
            foreach ($changes as $field) $stats[$field]++;
            if ($deleted && (in_array('created',$changes,true) || ($matched['deleted'] && in_array('identity',$changes,true)))) {
              q('DELETE FROM mp_excluded_skus WHERE sku=?',[$sku]);
              $stats['restored']++;
            }
            if ($code==='wb' && !$deleted && !$restoreDeleted && in_array('created',$changes,true))
              $wbCreated[$id]=[(string)$externalId,$wbStart];
            if (in_array('created', $changes, true)) $report['new_products'][] = ['id'=>$id,'sku'=>$sku,'name'=>$title,'source'=>$source];
          } catch (DomainException $e) {
            $stats['conflicts']++;
            $report['conflicts'][] = $source.' · '.$sku.($externalId !== '' ? ' · ID '.$externalId : '').': '.$e->getMessage();
          } catch (Throwable $e) { $report['errors'][]=$source.' · '.$sku.': '.$e->getMessage(); }
        }
        // Only commit a complete API sequence with no write errors. Deliberately skipped cards
        // stay in the report and are revisited when edited on WB or on the next full scan.
        if ($code==='wb' && $latest && $wholeMarket && count($report['errors']) === $errorsBeforeLoad
            && !mp_wb_outdated($latest['updatedAt']??null,$saved['updatedAt']??null)
            && (($latest['updatedAt']??null)!==($saved['updatedAt']??null) || ($latest['nmID']??0)>=($saved['nmID']??0))) {
          $saved = $latest + ['scope'=>$scope];
        }
        if ($cross && !empty($report['ymarket_review'])) {
          $report['conflicts'][]='Яндекс Маркет · отложено связей из-за расхождений кодов с Wildberries: '.count($report['ymarket_review']).'.';
        }
        if ($wholeMarket) {
          // A delta confirms the IDs it contains but says nothing about any other card.
          $previousMissing=mp_missing_ids($code);
          $nextMissing=($resume ? array_diff_key($previousMissing,$externalIds) : $missing) + $returning;
          if ($nextMissing!=$previousMissing) {
            mp_store_missing_ids($code,$nextMissing);
            // Even unchanged seller facts can now supply a different OKPD2 in the feed.
            $availabilityChanged=true;
          }
        }
      } catch (Throwable $e) { $report['errors'][]=$source.': '.$e->getMessage(); }
      finally {
        if (!empty($guard->wbRenames)) $report['wb_renamed']=$guard->wbRenames;
        if (!empty($guard->wbHeld)) {
          $stats['conflicts']+=count($guard->wbHeld);
          array_push($report['conflicts'],...$guard->wbHeld);
        }
        unset($spool,$cross,$guard);
      }
      if ($code==='wb') {
        // Only a completed WB pass can qualify fresh cards. Unrelated seller errors
        // still block the separate full-catalogue mode.
        $key='mp_wb_created.'.shop_id('mp');
        $proof=setting_global($key) ?: [];
        if (($proof['scope']??null)!==$scope) $proof=['scope'=>$scope,'cards'=>[]];
        $proof['verified']=0;
        if ($complete && ($wholeMarket || ($resume && !$stats['received'])) &&
            !$stats['conflicts'] && count($report['errors'])===$errorsBeforeLoad) {
          $proof['verified']=time();
          if (!$resume) foreach ($proof['cards'] as $pid=>[$nm]) {
            if (!isset($externalIds[$nm])) unset($proof['cards'][$pid]);
          }
          $proof['cards']=$wbCreated+$proof['cards'];
        }
        setting_save($key,$proof);
      }
      $report['sources'][$source]=$stats;
    }
    $scopeKeys=['wb'=>'wb_token','ozon'=>'ozon_api_key','ymarket'=>'ymarket_token'];
    if (!$resume && isset($scopeKeys[$only])) {
      foreach (array_diff_key($scopeKeys,[$only=>true]) as $key) $cfg[$key]='';
    }
    if ($photoProducts && cfg('mp_auto_fingerprint',true)) {
      try {
        require_once APP_DIR.'/lib/photo_scan.php';
        $report['photo_scan']=gallery_scan_pending(160,array_keys($photoProducts));
      } catch (Throwable $e) { $report['errors'][]='Проверка фотографий: '.$e->getMessage(); }
    }
    // A scheduled delta may be due even if mp-prices-only just completed.
    if ($only==='' || $only==='wb') {
      try { $report['code_check']=mp_repair_missing_codes($cfg); }
      catch (Throwable $error) { $report['errors'][]='Повторная проверка кодов не завершена. Следующая попытка при импорте.'; }
    }
    // Full and manually requested scans keep their original price refresh.
    if (!$resume || $refreshPrices) mp_refresh_prices($cfg,$report['errors']);
    if ($report['errors']) $report['status'] = 'partial';
    if ($resume) {
      // Keep the daily full-scan clock and other markets' diagnostics separate from the hourly delta.
      $previous['wb_delta'] = $report;
      $previous['wb_cursor'] = $saved;
      setting_save('mp_content_last',$previous);
      if ($refreshPrices) setting_save('mp_prices_last_run',['at'=>time(),'errors'=>$report['errors']]);
    } else {
      if ($saved) $report['wb_cursor'] = $saved;
      if ($only !== '') {
        // A manual check of one marketplace must not postpone the next complete import.
        $report['full_run'] = $previous['full_run'] ?? array_intersect_key($previous,['at'=>1,'status'=>1,'conflicts'=>1,'errors'=>1]);
        if ($only!=='wb' && $saved && isset($previous['wb_delta'])) $report['wb_delta'] = $previous['wb_delta'];
      }
      setting_save('mp_content_last',$report);
    }
    if (($availabilityChanged || !empty($report['reparsed']) || array_sum(array_column($report['sources'],'changed'))) && function_exists('avito_touch')) avito_touch();
    return $report;
  } finally { fclose($lock); }
}


// Run stores sequentially. Web cron and CLI share the same schedule and lock.
function mp_run_shops(bool $requestedOnly=false): string {
  $guard=fopen(cfg('data_dir').'/mp-scheduler.lock','c');
  if (!$guard || !flock($guard,LOCK_EX|LOCK_NB)) return 'busy';
  try {
    return shop_run('mp',static function() use ($requestedOnly) {
      $requested=setting_raw('mp_content_requested');
      if (!$requested && ($requestedOnly || setting_raw('mp_content_auto')===false)) return '';
      $cfg=mp_api_settings();
      if (!$requested && !$cfg['wb_token'] && !$cfg['ozon_api_key'] && !$cfg['ymarket_token']) return '';
      $last=setting_raw('mp_content_last');
      $full=$last['full_run'] ?? $last;
      $delay=($full['status']??'')==='partial'?21600:86400;
      if (!$requested && isset($last['catalog_import'],$full['at']) && strtotime($full['at'])>time()-$delay) {
        $lastPrices=setting_raw('mp_prices_last_run');
        $pricesDue=time()-max((int)($lastPrices['at']??0),strtotime($full['at']))>=3600;
        // A price-only job never reads WB characteristics or advances its cursor.
        // Use the last card attempt (including a failed delta) for the hourly limit.
        $wbAt=max(strtotime($full['at']),strtotime($last['wb_delta']['at'] ?? ''),
          isset($last['sources']['WB']) ? strtotime($last['at'] ?? '') : 0);
        if ($cfg['wb_token'] && time()-$wbAt>=3600
            && ($last['wb_cursor']['scope'] ?? '') === hash('sha256',$cfg['wb_token'])) {
          $report = mp_import_content(false,'wb',true,$pricesDue);
          return 'WB · '.$report['status'];
        }
        if (!$pricesDue) return '';
        $lock=fopen(cfg('data_dir').'/mp-content.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return 'busy';
        try {
          $errors=[];
          mp_refresh_prices($cfg,$errors);
          setting_save('mp_prices_last_run',['at'=>time(),'errors'=>$errors]);
        } finally { fclose($lock); }
        return 'prices';
      }
      $report=mp_import_content(!empty($requested['restore_deleted']), ($requested['source']??'')==='ymarket'?'ymarket':'');
      if ($requested && $report['status']!=='busy') {
        q('DELETE FROM settings WHERE key=? AND value=?',[shop_key('mp_content_requested'),json_encode($requested)]);
      }
      return $report['status']??'';
    });
  } finally { fclose($guard); }
}
