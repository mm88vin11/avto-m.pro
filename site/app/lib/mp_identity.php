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
  return $owners;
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

/** Resolve within a marketplace first. The seller code can bootstrap a candidate with a free slot. */
function mp_resolve_product(string $code, string $externalId, string $offer, string $link): array {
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
  if (($owners && $owners[0] !== $id) || ($ids && (int)$ids[0] !== $id)) {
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
  $key = mp_link_key($code,$link);
  $relinked = $key !== '' && mp_link_key($code,mp_product_link($id,$code)) === $key;
  return q("INSERT INTO mp_product_ids(market,external_id,product_id,offer_code,listing_key) VALUES(?,?,?,?,?)
    ON CONFLICT(market,external_id) DO UPDATE SET
      product_id=excluded.product_id,offer_code=excluded.offer_code,retired=0,
      listing_key=CASE WHEN excluded.listing_key<>'' THEN excluded.listing_key ELSE mp_product_ids.listing_key END
    WHERE (retired=0 AND (mp_product_ids.product_id=excluded.product_id OR (? AND mp_product_ids.product_id IS NULL))
      OR (retired=1 AND ? AND mp_product_ids.listing_key=excluded.listing_key))
      AND (mp_product_ids.product_id IS NULL OR mp_product_ids.offer_code<>excluded.offer_code
        OR (excluded.listing_key<>'' AND mp_product_ids.listing_key<>excluded.listing_key))",
    [$code,$externalId,$id,$offer,$key,$restore ? 1 : 0,$relinked ? 1 : 0])->rowCount() > 0;
}
