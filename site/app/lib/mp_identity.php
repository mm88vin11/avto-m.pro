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
  if ($code === 'avito' && ($id=mp_avito_link_id($url))!=='') return 'listing:'.$id;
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
  // During an import we check each identity before and again inside BEGIN IMMEDIATE.
  // A fresh random token per committed or rolled-back link edit avoids stale PHP owners.
  // Keep the single-lookup path for edits and for imports which mostly create new links.
  static $revision = null, $lookups = [], $index = [];
  // Read-only diagnostics can open a v30 database with only the general token (id=1).
  $current = q_val('SELECT token FROM catalog_generation WHERE id=3');
  if ($current===null && defined('AVTOM_AUDIT_DB')) $current=q_val('SELECT token FROM catalog_generation WHERE id=1');
  if ($current !== $revision) {
    $revision = $current;
    $lookups = $index = [];
  }
  $lookups[$code] = 1 + ($lookups[$code] ?? 0);
  if ($revision !== null && $lookups[$code] >= 6) {
    if (!isset($index[$code])) {
      $sql = 'SELECT pl.product_id,pl.url,0 AS legacy FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE m.code=?';
      if (in_array($code,['wb','avito'],true)) {
        $sql .= " UNION ALL SELECT p.id,p.{$code}_url,1 FROM products p WHERE p.{$code}_url IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id
                          WHERE pl.product_id=p.id AND m.code='$code')";
      }
      $owners = [];
      foreach (q($sql,[$code]) as $row) {
        $canonical = mp_link_key($code,$row['url']);
        if ($row['legacy'] && !preg_match('~^listing:[1-9][0-9]*$~D',$canonical)) continue;
        if ($canonical !== '') $owners[$canonical][] = (int)$row['product_id'];
      }
      $index[$code] = $owners;
    }
    return $index[$code][$key] ?? [];
  }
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
  if (in_array($code,['wb','avito'],true) && preg_match('~^listing:([1-9][0-9]*)$~D',$key,$m)) {
    foreach(q_all("SELECT p.id,p.{$code}_url AS url FROM products p WHERE instr(coalesce(p.{$code}_url,''),?)>0 AND NOT EXISTS (SELECT 1 FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE pl.product_id=p.id AND m.code=?)",[$m[1],$code]) as $r) {
      if (mp_link_key($code,$r['url'])===$key) $owners[]=(int)$r['id'];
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

/** Compare with active bindings of this seller only. Missing from an API list does not mean deleted. */
function mp_compare_source_ids(string $market,array $observed,array $renames=[]): array {
  $active=$excluded=[];
  foreach (q('SELECT external_id,product_id,retired FROM mp_product_ids WHERE shop_id=? AND market=?',
      [shop_id('mp'),$market]) as $row) {
    if (!empty($row['retired']) || !$row['product_id']) $excluded[$row['external_id']]=true;
    else $active[$row['external_id']]=true;
  }
  $missing=array_diff_key($active,$observed);
  $new=array_diff_key($observed,$active,$excluded);
  $verified=0;
  foreach ($renames as $to=>$from) {
    if (!isset($new[$to],$missing[$from['external_id']])) continue;
    unset($new[$to],$missing[$from['external_id']]);
    $verified++;
  }
  return [['active_ids'=>count($active),'observed_ids'=>count($observed),
    'exact_ids'=>count(array_intersect_key($active,$observed)), 'verified_renames'=>$verified,
    'missing_ids'=>count($missing),'new_ids'=>count($new),'inactive_ids'=>count(array_intersect_key($excluded,$observed))],$missing];
}

function mp_missing_ids(string $market): array {
  return setting_raw('mp_missing_ids.'.shop_id('mp').'.'.$market) ?: [];
}

function mp_store_missing_ids(string $market,array $missing): void {
  if ($missing!=mp_missing_ids($market)) setting_save('mp_missing_ids.'.shop_id('mp').'.'.$market,$missing);
}

/** Only compare with the seller's submitted spelling. Never generate a SKU.
 * Distinguish visual replacements (С → C) from transliteration (С → S). */
function mp_wb_sku_spellings(string $value): array {
  $value=mb_strtoupper($value);
  if (!preg_match('~[А-ЯЁ]~u',$value)) return [$value];
  $visual=strtr($value,['А'=>'A','В'=>'B','Е'=>'E','К'=>'K','М'=>'M','Н'=>'H',
    'О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X']);
  return array_unique([strtoupper(slugify($value)),strtoupper(slugify($visual))]);
}

/** Old seller codes are warnings for unbound offers, never proof of a match.
 * An exact key lookup keeps table uploads and large imports independent of history size. */
function mp_wb_sku_history_key(string $sku): string {
  return 'wb_sku_history.'.hash('sha256',mb_strtolower(trim($sku)));
}

function mp_wb_remember_sku(int $id,string $nmId,string $sku): void {
  if (trim($sku)==='' || $id<=0 || mp_external_id($nmId)==='') return;
  $key=mp_wb_sku_history_key($sku);
  $list=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[$key]),true) ?: [];
  $list[$id]=[shop_id('mp'),$nmId];
  setting_save($key,$list);
}

function mp_wb_previous_sku_owner(string $sku): int {
  if (trim($sku)==='') return 0;
  $history=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[mp_wb_sku_history_key($sku)]),true);
  $owner=0;
  foreach ((array)$history as $product=>[$shop,$nmId]) {
    if (!q_val("SELECT 1 FROM mp_product_ids WHERE market='wb' AND product_id=? AND external_id=? AND shop_id=? AND retired=0",[$product,$nmId,$shop])) continue;
    if ($owner && (int)$product!==$owner) throw new DomainException('Этот артикул раньше использовали несколько товаров. Проверьте номер WB и магазин.');
    $owner=(int)$product;
  }
  return $owner;
}

/** Never roll a product back when an older page finishes after a newer import. */
function mp_wb_outdated($incoming,$stored): bool {
  if (!$stored || !$incoming || $stored===$incoming) return false;
  foreach ([$incoming,$stored] as $time) {
    if (!is_string($time) || !preg_match('~^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)?$~D',$time)) return false;
  }
  try { return new DateTimeImmutable($incoming)<new DateTimeImmutable($stored); }
  catch (Exception $e) { return false; }
}

/** Reject visually equivalent names too, even if SQLite NOCASE misses Cyrillic. */
function mp_wb_sku_keys(string $sku): array {
  $compact=preg_replace('~[^a-zа-яё0-9]~iu','',$sku);
  return array_merge(['raw:'.mb_strtolower(trim($sku))],$compact==='' ? [] : mp_wb_sku_spellings($compact));
}

/** Products that mirrored the previous seller code continue to follow it.
 * A link/price refresh may have seen a new vendorCode before the content API.
 * A deferred rename remains scoped to the same seller, nmID and unchanged site SKU. */
function mp_wb_sku_matches(array $prior,string $sku,array $card,array $pending=[]): bool {
  $old=(string)$prior['site_sku'];
  if ($old==='' || $old===$sku || $sku===''
    || mp_external_id($card['nmID']??'')!==$prior['external_id']
    || (!is_string($card['vendorCode']??null) && !is_int($card['vendorCode']??null))
    || trim((string)$card['vendorCode'])!==$sku) return false;
  if ($prior['offer_code']===$old || $pending===[(int)$prior['shop_id'],$prior['external_id'],$old]) return true;
  $saved=json_decode((string)($prior['card_fields']??''),true,512,JSON_BIGINT_AS_STRING);
  return (string)($saved[0]??'')===$prior['external_id'] && trim((string)($saved[1]??''))===$old;
}

function mp_wb_sku_problem(string $sku): string {
  if ($sku==='' || mb_strlen($sku)>120 || preg_match('~[\p{C}<>]~u',$sku) || !preg_match('~[\p{L}\p{N}]~u',$sku))
    return 'Проверьте формат артикула продавца WB.';
  if (preg_match('~\b(?:или|обнулить|отключить|удалить)\b~iu',$sku))
    return 'Вместо одного артикула WB прислал варианты или служебную пометку.';
  return '';
}

/**
 * Check collisions before creating a site product or correcting its SKU.
 * A different seller code plus a known barcode is a reason to review, never
 * to take ownership. Build the GTIN index lazily, outside the SQLite write lock.
 */
final class MpImportGuard {
  private array $offers=[], $codes=[], $incoming=[], $deletions=[], $deletedListings=[];
  private ?int $version=null;
  private array $wbBatch=[], $wbOwners=[];
  public array $wbRenames=[], $wbHeld=[];
  private ?int $wbVersion=null;

  public function observe(array $attrs,string $wbOffer=''): void {
    foreach (mp_verified_gtins(mp_fact_values($attrs['trade-ean']??[])) as $n)
      $this->incoming[$n]=1+($this->incoming[$n]??0);
    if ($wbOffer!=='') foreach (mp_wb_sku_keys($wbOffer) as $key) $this->wbBatch[$key]=1+($this->wbBatch[$key]??0);
  }

  public function uniqueWbCorrection(int $id,string $next): bool {
    $keys=mp_wb_sku_keys($next);
    if (!$keys || (($previous=mp_wb_previous_sku_owner($next)) && $previous!==$id)) return false;
    foreach ($keys as $key) if (($this->wbBatch[$key]??0)>1) return false;
    $version=(int)q_val('PRAGMA data_version');
    if ($this->wbVersion!==$version) {
      $this->wbOwners=[];
      $excluded=q_val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mp_excluded_skus'")
        ? ' UNION ALL SELECT 0,sku FROM mp_excluded_skus' : '';
      foreach (q("SELECT id,sku FROM products
          UNION ALL SELECT product_id,offer_code FROM mp_product_ids WHERE retired=0
          UNION ALL SELECT entity_id,json_extract(data,'$.sku') FROM drafts WHERE entity='product'".$excluded) as $row) {
        foreach (mp_wb_sku_keys((string)$row['sku']) as $key) {
          $owner=(int)$row['id'];
          if (isset($this->wbOwners[$key]) && $this->wbOwners[$key]!==$owner) $owner=0;
          $this->wbOwners[$key]=$owner;
        }
      }
      $this->wbVersion=$version;
    }
    foreach ($keys as $key) if (($this->wbOwners[$key]??$id)!==$id) return false;
    return true;
  }

  private function refresh(string $market,bool $writing,bool $restore): void {
    $version=(int)q_val('PRAGMA data_version');
    if ($this->version===$version) return;
    if ($writing) throw new RuntimeException('Каталог изменился во время сверки. Повторите импорт.');
    $this->offers=$this->codes=$this->deletions=$this->deletedListings=[];
    if ($market==='ymarket') {
      foreach (q("SELECT listing_key FROM mp_product_ids WHERE market='ymarket' AND shop_id=? AND retired=0
        AND product_id IS NULL AND listing_key<>''",[shop_id('mp')]) as $row) $this->deletedListings[$row['listing_key']]=true;
    }
    $sql=$this->incoming
      ? "SELECT i.product_id,i.offer_code,json_extract(c.payload,'$.attributes.trade-ean') AS codes
         FROM mp_product_ids i LEFT JOIN mp_product_content c
         ON c.product_id=i.product_id AND c.market=i.market AND c.external_id=i.external_id"
      : 'SELECT i.product_id,i.offer_code,NULL AS codes FROM mp_product_ids i';
    foreach (q($sql.' WHERE i.retired=0 AND i.product_id IS NOT NULL') as $row) {
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      $id=(int)$row['product_id'];
      if ($row['offer_code']!=='') $this->offers[mb_strtolower(trim($row['offer_code']))][$id]=true;
      if (!$row['codes']) continue;
      foreach (mp_verified_gtins((array)json_decode($row['codes'],true)) as $n)
        if (isset($this->incoming[$n])) $this->codes[$n][$id]=true;
    }
    if ($restore) {
      // ON DELETE SET NULL intentionally erases product_id. Require the exact
      // sibling links from the same deletion snapshot, even across retries.
      foreach (q("SELECT id,data FROM versions WHERE entity='product' AND action='delete' ORDER BY id") as $v) {
        if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
        $links=[];
        foreach (draft_links(json_decode($v['data'],true) ?: []) as $market=>$url) {
          if (in_array($market,['wb','ozon','ymarket'],true) && ($key=mp_link_key($market,$url))!=='') $links[$market]=$key;
        }
        foreach ($links as $market=>$key) $this->deletions[$market][$key]=[(int)$v['id'],$links];
      }
    }
    $this->version=$version;
  }

  /** Return a sibling restored from this deletion in this same shop, if any. */
  private function restored(string $market,string $external,array $gtins): array {
    $shop=shop_id('mp');
    $key=q_val('SELECT listing_key FROM mp_product_ids WHERE market=? AND external_id=? AND shop_id=? AND retired=0 AND product_id IS NULL',
      [$market,$external,$shop]);
    [$version,$links]=$this->deletions[$market][$key]??[0,[]];
    $id=0;
    foreach ($links as $source=>$listing) {
      if ($source===$market) continue;
      foreach (q("SELECT i.product_id,s.value,json_extract(c.payload,'$.attributes.trade-ean') AS codes
        FROM mp_product_ids i LEFT JOIN settings s ON s.key='mp_import_stamp.'||i.product_id
        LEFT JOIN mp_product_content c ON i.market=c.market AND i.product_id=c.product_id AND i.external_id=c.external_id
        WHERE i.market=? AND i.listing_key=? AND i.shop_id=? AND i.retired=0 AND i.product_id IS NOT NULL",[$source,$listing,$shop]) as $row) {
        $candidate=(int)$row['product_id'];
        $stamp=json_decode($row['value']??'{}',true);
        if (($stamp['restored_from']??null)!==$version || ($id && $id!==$candidate))
          throw new DomainException('Ссылки удалённой карточки уже используются. Проверьте восстановление вручную.');
        $known=mp_verified_gtins((array)json_decode($row['codes']??'[]',true));
        if ($known && $gtins && !array_intersect($gtins,$known))
          throw new DomainException('Штрихкоды восстановленного товара №'.$candidate.' и площадки расходятся. Проверьте привязку.');
        $id=$candidate;
      }
    }
    if ($id && (mp_product_link($id,$market)!=='' || q_val('SELECT 1 FROM mp_product_ids WHERE product_id=? AND market=?',[$id,$market])))
      throw new DomainException('У восстановленного товара №'.$id.' уже есть другая привязка этой площадки.');
    return [$id,$version];
  }

  public function check(array $matched,string $market,string $external,string $sku,string $link,array $gtins,bool $restore,bool $writing=false): array {
    if ($matched['id'] || ($matched['deleted'] && !$restore)) return $matched;
    $this->refresh($market,$writing,$restore);
    // A new Yandex offerId changes the identity hash even when marketSku is
    // unchanged. Do not silently recreate a deleted listing under that hash.
    if (!$matched['deleted'] && $this->deletedListings && isset($this->deletedListings[mp_link_key($market,$link)])) {
      if ($restore) throw new DomainException('У удалённой карточки Яндекс Маркета изменился offerId. Проверьте точную ссылку перед восстановлением.');
      return ['id'=>0,'deleted'=>true];
    }
    if ($matched['deleted']) {
      [$matched['id'],$matched['restored_from']]=$this->restored($market,$external,$gtins);
    }
    $id=$matched['id'];
    $owners=$this->offers[mb_strtolower($sku)]??[];
    if ($matched['deleted']) foreach (q('SELECT id FROM products WHERE sku=? COLLATE NOCASE',[$sku]) as $row)
      $owners[(int)$row['id']]=true;
    unset($owners[$id]);
    if ($owners) throw new DomainException('Артикул продавца уже связан с товаром №'.array_key_first($owners).'. Проверьте магазин и ID.');
    foreach ($gtins as $n) {
      $owners=$this->codes[$n]??[];
      unset($owners[$id]);
      if ($owners) throw new DomainException('GTIN совпал с товаром №'.array_key_first($owners).'. Проверьте артикул и ссылку перед созданием товара.');
      if (($this->incoming[$n]??0)>1) throw new DomainException('GTIN повторяется в нескольких карточках площадки. Проверьте артикулы и ссылки.');
    }
    return $matched;
  }
}

/** An internal SKU can be stale after a seller rename. Do not cross shop boundaries on SKU alone. */
function mp_offer_candidate(string $code, string $offer, array $gtins): int {
  if ($offer === '') return 0;
  $ids = array_column(q_all('SELECT id FROM products WHERE sku=? COLLATE NOCASE', [$offer]),'id');
  $matches = q_all('SELECT product_id,market,external_id FROM mp_product_ids WHERE shop_id=? AND offer_code=? COLLATE NOCASE
    AND market<>? AND retired=0 AND product_id IS NOT NULL', [shop_id('mp'),$offer,$code]);
  $ids = array_unique(array_merge($ids,array_column($matches,'product_id')));
  if (count($ids)>1) throw new DomainException('Артикул указывает на несколько товаров. Проверьте ссылки на площадки.');
  $past=mp_wb_previous_sku_owner($offer);
  if ($past && (!$ids || (int)reset($ids)!==$past))
    throw new DomainException('Это прежний артикул товара №'.$past.'. Уточните номер WB или точную ссылку. Новая карточка не создана.');
  if (!$ids) return 0;
  $id = (int)reset($ids);
  $bindings = q_all("SELECT i.market,i.shop_id,i.offer_code,json_extract(c.payload,'$.attributes.trade-ean') AS codes
    FROM mp_product_ids i LEFT JOIN mp_product_content c ON c.market=i.market AND c.product_id=i.product_id AND i.external_id=c.external_id
    WHERE i.product_id=? AND i.retired=0", [$id]);
  $other = $same = $verified = false;
  foreach ($bindings as $row) {
    if ((int)$row['shop_id'] !== shop_id('mp')) { $other = true; continue; }
    $same = true;
    if ($row['market'] === $code) continue;
    $known = mp_verified_gtins((array)json_decode($row['codes'] ?? '[]', true));
    if (!$known || !$gtins) continue;
    if (!array_intersect($gtins,$known)) throw new DomainException('Артикул совпал, но штрихкоды товара №'.$id.' расходятся. Проверьте привязку.');
    $verified = true;
  }
  if ($other && !$same) throw new DomainException('Артикул уже используется другим магазином. Привяжите точную ссылку вручную.');
  if ($same && !$verified) {
    if (!$matches) throw new DomainException('На площадках у товара №'.$id.' уже другой артикул. Проверьте соответствие по ссылке или GTIN.');
    $current=false;
    foreach ($matches as $match) {
      if (!isset(mp_missing_ids($match['market'])[$match['external_id']])) { $current=true; break; }
    }
    if (!$current) throw new DomainException('Артикул совпал только с прежней карточкой товара №'.$id.', отсутствующей в последней полной выгрузке. Нужна точная ссылка или совпадающий GTIN.');
  }
  if ($code === 'wb' && !$verified) throw new DomainException('Артикул продавца совпал с внутренним артикулом, но nmID не привязан. Укажите точную ссылку WB в существующей карточке.');
  return $id;
}

/** WB: numeric article (nmID) is the identity; seller article is mutable metadata. */
function mp_wb_resolve_product(string $externalId, string $offer, string $link, array $gtins = []): array {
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
  // Ozon/Market may have been imported first. Require both SKU and verified GTIN to fill the free WB slot.
  if ($id=mp_offer_candidate('wb',$offer,$gtins)) {
    if (mp_product_link($id,'wb')!=='' || q_val("SELECT wb_url FROM products WHERE id=?",[$id])
        || q_val("SELECT 1 FROM mp_product_ids WHERE market='wb' AND product_id=?",[$id])) {
      throw new DomainException('У товара №'.$id.' уже есть другая карточка WB.');
    }
    return ['id'=>$id,'deleted'=>false];
  }
  if (norm_code($offer)!=='' && q_val("SELECT id FROM products WHERE sku_norm=? LIMIT 1",[norm_code($offer)])) {
    throw new DomainException('Артикул продавца совпал с внутренним артикулом, но nmID не привязан. Укажите точную ссылку WB в существующей карточке.');
  }
  return ['id'=>0,'deleted'=>false];
}

/** Resolve within a marketplace first. The seller code can bootstrap a candidate with a free slot. */
function mp_resolve_product(string $code, string $externalId, string $offer, string $link, array $gtins = [], ?MpCrossShop $cross = null): array {
  if ($externalId!=='' && ($owner=q_val('SELECT shop_id FROM mp_product_ids WHERE market=? AND external_id=?',[$code,$externalId]))!==null && (int)$owner!==shop_id('mp')) {
    throw new DomainException('Этот ID уже привязан к другому магазину. Проверьте ключи продавца.');
  }
  if ($code==='wb') return mp_wb_resolve_product($externalId,$offer,$link,$gtins);
  $result = ['id'=>0, 'deleted'=>false];
  $identity = $externalId !== '' ? q_one('SELECT product_id,retired,listing_key FROM mp_product_ids WHERE market=? AND external_id=?', [$code,$externalId]) : null;
  $key = mp_link_key($code,$link);
  $owners = mp_link_owners($code,$key);
  if ($identity && (int)$identity['retired'] && (!$owners || $identity['listing_key'] !== $key)) {
    throw new DomainException('Привязка отключена вручную. Чтобы вернуть её, добавьте точную ссылку на карточку.');
  }
  // Market's offerId is a seller code. Reusing it for a different buyer
  // listing must not replace the previous part's documents or classifications.
  if ($code==='ymarket' && $identity && $key!=='' && $identity['listing_key']!=='' && $identity['listing_key']!==$key)
    throw new DomainException('У этого артикула Яндекс Маркета изменился marketSku. Проверьте ссылку и принадлежность товара.');
  $result['deleted'] = $identity && !$identity['product_id'] && !(int)$identity['retired'];
  if (count($owners)>1) throw new DomainException('Ссылка уже есть у нескольких товаров сайта.');
  if ($result['deleted']) {
    if ($owners) throw new DomainException('Ссылка удалённого товара уже используется. Уточните привязку вручную.');
    return $result;
  }
  $verifiedId=0;
  if ($cross && $code==='ymarket' && !$identity) {
    $verifiedId=$cross->resolve($externalId,$offer,$gtins,$key);
    if ($verifiedId && $owners && $owners!==[$verifiedId]) throw new DomainException('Проверьте владельца ссылки Маркета.');
  }
  $candidate = $owners || !empty($identity['product_id']) ? 0 : ($verifiedId ?: mp_offer_candidate($code,$offer,$gtins));
  if (!$candidate && !$owners && empty($identity['product_id']) && norm_code($offer) !== ''
      && q_val('SELECT id FROM products WHERE sku_norm=? LIMIT 1', [norm_code($offer)])) {
    throw new DomainException('Есть похожий артикул. Для привязки добавьте точную ссылку на карточку площадки.');
  }
  $id = (int)($identity['product_id'] ?? $owners[0] ?? $candidate);
  if (!$id) return $result;
  // A verified product ID is stronger than the seller's mutable offer code.
  if ($owners && ($owners[0] !== $id || (empty($identity['product_id']) && $offer!==''
      && q_val('SELECT id FROM products WHERE sku=? COLLATE NOCASE AND id<>?',[$offer,$id])))) {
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
    WHERE mp_product_ids.shop_id=excluded.shop_id AND (retired=0 AND (mp_product_ids.product_id=excluded.product_id OR (? AND mp_product_ids.product_id IS NULL))
      OR (retired=1 AND ? AND mp_product_ids.listing_key=excluded.listing_key))
      AND (mp_product_ids.product_id IS NULL OR mp_product_ids.offer_code<>excluded.offer_code
        OR (excluded.listing_key<>'' AND mp_product_ids.listing_key<>excluded.listing_key))",
    [$code,$externalId,$id,$offer,$key,shop_id('mp'),$restore ? 1 : 0,$relinked ? 1 : 0])->rowCount() > 0;
}

/** Only GS1 codes with a valid check digit can corroborate an offer rename. */
function mp_verified_gtins(array $values): array {
  $codes = [];
  foreach ($values as $text) foreach (preg_split('~[,;\s]+~', (string)$text) ?: [] as $code) {
    if (!preg_match('~^(?:[0-9]{8}|[0-9]{12,14})$~D', $code) || trim($code,'0')==='') continue;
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
  foreach (q("SELECT i.external_id,i.product_id,i.listing_key,json_extract(c.payload,'$.attributes.trade-ean') AS barcodes FROM mp_product_ids i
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
    $priorCodes = mp_verified_gtins((array)json_decode($old['barcodes'] ?? '[]',true));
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
    WHERE market='ymarket' AND external_id=? AND product_id=? AND listing_key=? AND retired=0 AND shop_id=?",
    [$old['external_id'], $old['product_id'], $old['listing_key'],shop_id('mp')]);
  if ($updated->rowCount() !== 1) throw new DomainException('Привязка Яндекс Маркета изменилась во время импорта.');
  q("INSERT INTO mp_product_ids (market,external_id,product_id,offer_code,listing_key,shop_id) VALUES ('ymarket',?,?,?,?,?)",
    [$next, $old['product_id'], $offer, $old['listing_key'],shop_id('mp')]);
  q("UPDATE mp_product_content SET external_id=? WHERE product_id=? AND market='ymarket' AND external_id=?", [$next, $old['product_id'], $old['external_id']]);
  q("UPDATE mp_product_payloads SET external_id=? WHERE product_id=? AND market='ymarket' AND external_id=?", [$next, $old['product_id'], $old['external_id']]);
}
