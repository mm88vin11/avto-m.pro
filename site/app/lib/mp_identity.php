<?php
if (!defined('AVTOM')) exit;

function mp_external_id($value): string {
  $value = (string)$value;
  return preg_match('~^[1-9][0-9]{0,19}$~D', $value) ? $value : '';
}

function mp_link_key(string $code, string $url): string {
  if ($url === '' || !mp_link_ok($url, $code)) return '';
  $path = rtrim((string)parse_url($url, PHP_URL_PATH), '/');
  $host = strtolower((string)parse_url($url, PHP_URL_HOST));
  $id = mp_price_listing_id($code, $url);
  if ($id !== '') return 'listing:'.$id;
  if ($code === 'avito' && preg_match('~_(\d+)$~D', $path, $m)) return 'listing:'.$m[1];
  parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
  if ($code === 'ymarket' && $host === 'market.yandex.ru' && preg_match('~^/(?:product(?:--[^/]*)?/|card/(?:[^/]+/)?)(\d+)$~D', $path, $m)) {
    $offer = $query['offerid'] ?? $query['offerId'] ?? '';
    return 'listing:'.$m[1].(is_string($offer) && $offer !== '' ? ':'.$offer : '');
  }
  $tracking = ['from','ref','yclid','wbraid','gclid','fbclid'];
  $query = array_filter($query, fn($k) => !str_starts_with((string)$k, 'utm_') && !in_array($k, $tracking, true), ARRAY_FILTER_USE_KEY);
  ksort($query);
  return 'url:'.preg_replace('~^www\.~', '', $host).$path.($query ? '?'.http_build_query($query) : '');
}

function mp_link_owners(string $code, string $key): array {
  if ($key === '') return [];
  $sql = 'SELECT pl.product_id,pl.url FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE m.code=?';
  $args = [$code];
  if (preg_match('~^listing:([0-9]+)~D',$key,$match)) {
    $sql .= ' AND instr(pl.url,?)>0';
    $args[] = $match[1];
  }
  $rows = q_all($sql,$args);
  $owners = [];
  foreach ($rows as $row) {
    if (mp_link_key($code, $row['url']) === $key) $owners[] = (int)$row['product_id'];
  }
  if ($code==='wb' && preg_match('~^listing:([1-9][0-9]*)$~D',$key,$m)) {
    foreach(q_all("SELECT p.id,p.wb_url FROM products p WHERE instr(coalesce(p.wb_url,''),?)>0 AND NOT EXISTS (SELECT 1 FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE pl.product_id=p.id AND m.code='wb')",[$m[1]]) as $r) {
      if (mp_link_key('wb',$r['wb_url'])===$key) $owners[]=(int)$r['id'];
    }
  }
  return array_values(array_unique($owners));
}

function mp_product_link(int $id, string $code): string {
  return (string)q_val('SELECT pl.url FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE pl.product_id=? AND m.code=?', [$id,$code]);
}

function mp_link_conflict(int $id, string $code, string $url): ?string {
  if ($url === '' || $url === mp_product_link($id, $code)) return null;
  $key = mp_link_key($code, $url);
  if ($key === '') return 'Проверьте адрес страницы товара.';
  $others = array_diff(mp_link_owners($code, $key), [$id]);
  if ($others) return 'Ссылка уже привязана к товару №'.reset($others).'. Сначала проверьте его карточку.';
  return null;
}

/** WB: numeric article (nmID) is the identity; seller article is mutable metadata. */
function mp_wb_resolve_product(string $externalId, string $offer, string $link): array {
  $externalId = mp_external_id($externalId);
  if ($externalId === '' || mp_link_key('wb',$link) !== 'listing:'.$externalId) {
    throw new DomainException('WB не вернул корректный артикул WB (nmID). Карточка не изменена.');
  }
  $identity=q_one('SELECT product_id,retired,listing_key FROM mp_product_ids WHERE market=? AND external_id=?',['wb',$externalId]);
  $key='listing:'.$externalId;
  $owners=mp_link_owners('wb',$key);
  if (count($owners)>1) throw new DomainException('Один артикул WB привязан к нескольким товарам. Проверьте ссылки; автоматическое объединение отключено.');
  if ($identity && (int)$identity['retired'] && (!$owners || $identity['listing_key']!==$key)) {
    throw new DomainException('Привязка WB отключена вручную. Для восстановления укажите точную ссылку на карточку.');
  }
  if ($identity && !$identity['product_id'] && !(int)$identity['retired']) {
    if ($owners) throw new DomainException('Ранее удалённый nmID уже указан в другой карточке. Проверьте привязку вручную.');
    return ['id'=>0,'deleted'=>true];
  }
  $id=(int)($identity['product_id'] ?? $owners[0] ?? 0);
  if ($id) {
    if ($owners && $owners[0]!==$id) throw new DomainException('Сохранённый nmID и ссылка принадлежат разным товарам.');
    $bound=(string)q_val('SELECT external_id FROM mp_product_ids WHERE market=? AND product_id=?',['wb',$id]);
    if ($bound!=='' && $bound!==$externalId) throw new DomainException('У товара уже привязан другой nmID.');
    $old=mp_product_link($id,'wb');
    if ($old==='') $old=(string)q_val('SELECT wb_url FROM products WHERE id=?',[$id]);
    if ($old!=='' && mp_link_key('wb',$old)!==$key) throw new DomainException('Ссылка WB не соответствует сохранённому nmID.');
    return ['id'=>$id,'deleted'=>false];
  }
  // A pending edit may contain an exact WB URL not yet published. Do not create a second card.
  foreach (q_all("SELECT entity_id,data FROM drafts WHERE entity='product' AND instr(data,?)>0",[$externalId]) as $draft) {
    $d=json_decode($draft['data'],true);
    if (is_array($d) && mp_link_key('wb',(string)($d['links']['wb'] ?? $d['wb_url'] ?? ''))===$key) {
      throw new DomainException('Артикул WB уже указан в черновике товара №'.$draft['entity_id'].'. Опубликуйте правки перед импортом.');
    }
  }
  // Internal SKU is never an identity for WB; only use it as a collision guard before creation.
  if ($offer!=='' && q_val("SELECT id FROM products WHERE sku=? COLLATE NOCASE OR (sku_norm<>'' AND sku_norm=?) LIMIT 1",[$offer,norm_code($offer)])) {
    throw new DomainException('Артикул продавца совпал с внутренним артикулом, но nmID не привязан. Укажите точную ссылку WB в существующей карточке.');
  }
  return ['id'=>0,'deleted'=>false];
}

/** Resolve within a marketplace first. The seller code can bootstrap a candidate with a free slot. */
function mp_resolve_product(string $code, string $externalId, string $offer, string $link): array {
  if ($externalId!=='' && ($owner=q_val('SELECT shop_id FROM mp_product_ids WHERE market=? AND external_id=?',[$code,$externalId]))!==null && (int)$owner!==shop_id('mp')) {
    throw new DomainException('Этот ID уже привязан к другому магазину. Проверьте ключи продавца.');
  }
  if ($code==='wb') return mp_wb_resolve_product($externalId,$offer,$link);
  $result = ['id'=>0, 'deleted'=>false];
  $identity = $externalId !== '' ? q_one('SELECT product_id,retired,listing_key FROM mp_product_ids WHERE market=? AND external_id=?', [$code,$externalId]) : null;
  $key = mp_link_key($code,$link);
  $owners = mp_link_owners($code,$key);
  if ($identity && (int)$identity['retired'] && (!$owners || $identity['listing_key'] !== $key)) {
    throw new DomainException('Привязка отключена вручную. Чтобы вернуть её, добавьте точную ссылку на карточку.');
  }
  $result['deleted'] = $identity && !$identity['product_id'] && !(int)$identity['retired'];
  if (count($owners)>1) throw new DomainException('Ссылка уже есть у нескольких товаров сайта.');
  $ids = array_column(q_all('SELECT id FROM products WHERE sku=? COLLATE NOCASE', [$offer]),'id');
  if (!$ids && !$owners && empty($identity['product_id']) && norm_code($offer) !== ''
      && q_val('SELECT id FROM products WHERE sku_norm=? LIMIT 1', [norm_code($offer)])) {
    throw new DomainException('Есть похожий артикул. Для привязки добавьте точную ссылку на карточку площадки.');
  }
  if (count($ids)>1) throw new DomainException('Артикул совпадает с несколькими товарами сайта.');
  $id = (int)($identity['product_id'] ?? $owners[0] ?? $ids[0] ?? 0);
  if (!$id) return $result;
  // A verified product ID is stronger than the seller's mutable offer code.
  if (($owners && $owners[0] !== $id) || (empty($identity['product_id']) && $ids && (int)$ids[0] !== $id)) {
    throw new DomainException('ID, ссылка и артикул указывают на разные товары. Привязки сохранены.');
  }
  $bound = (string)q_val('SELECT external_id FROM mp_product_ids WHERE market=? AND product_id=?',[$code,$id]);
  if ($externalId !== '' && $bound !== '' && $bound !== $externalId) {
    throw new DomainException('У товара №'.$id.' уже есть другая карточка этой площадки.');
  }
  $oldUrl = mp_product_link($id,$code);
  if (!$identity && $oldUrl !== '' && ($key === '' || mp_link_key($code,$oldUrl) !== $key)) {
    throw new DomainException('У товара №'.$id.' уже есть другая ссылка этой площадки.');
  }
  if ($externalId === '' && !$owners) throw new DomainException('API не вернул ID карточки для надёжной привязки.');
  $result['id'] = $id;
  return $result;
}

function mp_identity_save(int $id, string $code, string $externalId, string $offer, string $link, bool $restore = false): bool {
  if ($externalId === '') return false;
  if ($code==='wb' && $offer==='') $offer=(string)q_val('SELECT offer_code FROM mp_product_ids WHERE market=? AND external_id=?',[$code,$externalId]);
  $key = mp_link_key($code,$link);
  $relinked = $key !== '' && mp_link_key($code,mp_product_link($id,$code)) === $key;
  return q("INSERT INTO mp_product_ids(market,external_id,product_id,offer_code,listing_key,shop_id) VALUES(?,?,?,?,?,?)
    ON CONFLICT(market,external_id) DO UPDATE SET
      product_id=excluded.product_id,offer_code=excluded.offer_code,retired=0,
      listing_key=CASE WHEN excluded.listing_key<>'' THEN excluded.listing_key ELSE mp_product_ids.listing_key END
    WHERE (retired=0 AND (mp_product_ids.product_id=excluded.product_id OR (? AND mp_product_ids.product_id IS NULL))
      OR (retired=1 AND ? AND mp_product_ids.listing_key=excluded.listing_key))
      AND (mp_product_ids.product_id IS NULL OR mp_product_ids.offer_code<>excluded.offer_code
        OR (excluded.listing_key<>'' AND mp_product_ids.listing_key<>excluded.listing_key))",
    [$code,$externalId,$id,$offer,$key,shop_id('mp'),$restore ? 1 : 0,$relinked ? 1 : 0])->rowCount() > 0;
}

/** Only GS1 codes with a valid check digit can corroborate an offer rename. */
function mp_verified_gtins(array $values): array {
  $codes = [];
  foreach ($values as $text) foreach (preg_split('~[,;\s]+~', (string)$text) ?: [] as $code) {
    if (!preg_match('~^(?:[0-9]{8}|[0-9]{12,14})$~D', $code)) continue;
    $sum = 0;
    $length = strlen($code);
    for ($i = $length - 2, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) $sum += (int)$code[$i] * $weight;
    if ((10 - $sum % 10) % 10 === (int)$code[$length - 1]) $codes[] = str_pad($code, 14, '0', STR_PAD_LEFT);
  }
  $codes = array_values(array_unique($codes));
  sort($codes);
  return $codes;
}

function mp_ymarket_renames(string $business, array $cards): array {
  $present = [];
  $incoming = [];
  foreach ($cards as $card) {
    $id = (string)$card[8];
    $present[$id] = true;
    $key = mp_link_key('ymarket', (string)$card[6]);
    if ($key !== '') $incoming[$key][] = $card;
  }
  $byKey = [];
  foreach (q_all("SELECT i.external_id,i.product_id,i.listing_key,c.payload FROM mp_product_ids i
    JOIN mp_product_content c ON c.product_id=i.product_id AND c.market=i.market AND c.external_id=i.external_id
    WHERE i.market='ymarket' AND i.external_id LIKE ? AND i.retired=0 AND i.listing_key<>'' AND i.shop_id=?", [$business . ':%',shop_id('mp')]) as $row) {
    $byKey[$row['listing_key']][] = $row;
  }
  $renames = [];
  foreach ($incoming as $key => $offers) {
    if (count($offers) !== 1 || count($byKey[$key] ?? []) !== 1) continue;
    $old = $byKey[$key][0];
    $new = $offers[0];
    if (isset($present[$old['external_id']]) || q_val("SELECT 1 FROM mp_product_ids WHERE market='ymarket' AND external_id=?", [$new[8]])) continue;
    $saved = json_decode($old['payload'], true);
    $priorCodes = mp_verified_gtins((array)($saved['attributes']['trade-ean'] ?? []));
    $nextCodes = mp_verified_gtins(mp_fact_values($new[2]['trade-ean'] ?? []));
    if (!$priorCodes || $priorCodes !== $nextCodes || mp_link_owners('ymarket', $key) !== [(int)$old['product_id']]) continue;
    $renames[$new[8]] = $old;
  }
  return $renames;
}

/** Called inside the same write transaction as product, draft and source updates. */
function mp_apply_ymarket_rename(array $old, string $next, string $offer): void {
  if (mp_link_owners('ymarket', $old['listing_key']) !== [(int)$old['product_id']]) throw new DomainException('Ссылка Яндекс Маркета изменилась во время импорта.');
  $updated = q("UPDATE mp_product_ids SET product_id=NULL, retired=1
    WHERE market='ymarket' AND external_id=? AND product_id=? AND listing_key=? AND retired=0",
    [$old['external_id'], $old['product_id'], $old['listing_key']]);
  if ($updated->rowCount() !== 1) throw new DomainException('Привязка Яндекс Маркета изменилась во время импорта.');
  q("INSERT INTO mp_product_ids (market,external_id,product_id,offer_code,listing_key,shop_id) VALUES ('ymarket',?,?,?,?,?)",
    [$next, $old['product_id'], $offer, $old['listing_key'],shop_id('mp')]);
  q("UPDATE mp_product_content SET external_id=? WHERE product_id=? AND market='ymarket' AND external_id=?", [$next, $old['product_id'], $old['external_id']]);
  q("UPDATE mp_product_payloads SET external_id=? WHERE product_id=? AND market='ymarket' AND external_id=?", [$next, $old['product_id'], $old['external_id']]);
}
