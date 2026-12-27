<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__.'/strut_measure.php';

/* ================= справочники ================= */

function categories_all($onlyPublished = true, bool $refresh = false) {
  static $c = [];
  if ($refresh) $c = [];
  $k = (int)$onlyPublished;
  if (!isset($c[$k])) {
    $rows = q_all('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.published = 1) AS cnt FROM categories c ' . ($onlyPublished ? 'WHERE c.published = 1 ' : '') . 'ORDER BY c.sort, c.name');
    $c[$k] = array_column($rows, null, 'id');
  }
  return $c[$k];
}
/** Категории для витрины: опубликованные и с товарами */
function categories_visible() { return array_filter(catalog_groups(), fn($c) => $c['cnt'] > 0); }
function category_by_slug($slug) { foreach (catalog_groups() as $group) if ($group['slug']===$slug) return $group; $legacy = q_one('SELECT id,name FROM categories WHERE slug = ? AND published = 1', [$slug]); return $legacy ? catalog_groups()[catalog_group_for($legacy)] : null; }

function brands_all($onlyPublished = true, bool $refresh = false) {
  static $b = [];
  if ($refresh) $b = [];
  $k = (int)$onlyPublished;
  if (!isset($b[$k])) $b[$k] = array_column(q_all('SELECT b.*, (SELECT COUNT(*) FROM products p WHERE p.brand_id = b.id AND p.published = 1) AS cnt FROM brands b ' . ($onlyPublished ? 'WHERE b.published = 1 ' : '') . 'ORDER BY b.sort, b.name'), null, 'id');
  return $b[$k];
}
function attributes_all(bool $refresh = false) {
  static $a = null;
  if ($refresh) $a = null;
  if ($a === null) $a = array_column(q_all('SELECT * FROM attributes ORDER BY sort, name'), null, 'id');
  return $a;
}
function attribute_by_code($code) { foreach (attributes_all() as $a) if ($a['code'] === $code) return $a; return null; }

function photo_row($id) {
  static $c = [];
  if (!$id) return null;
  if (!array_key_exists($id, $c)) $c[$id] = q_one('SELECT * FROM photos WHERE id = ?', [$id]);
  return $c[$id];
}

/* ================= товары ================= */

function catalog_compat_model_index(): array {
  static $models;
  if ($models!==null) return $models;
  $models=[];
  foreach(q_all('SELECT m.id AS model_id,m.name AS model_name,m.slug AS model_slug,m.aliases AS model_aliases,mk.name AS make_name,mk.slug AS make_slug,mk.aliases AS make_aliases FROM models m JOIN makes mk ON m.make_id=mk.id') as $model){
    $name = preg_replace(['~\biii\b~i','~\bii\b~i','~\bi\b~i'],['3','2','1'],$model['model_name']);
    foreach ([$model['model_name'],$model['make_name'].' '.$model['model_name'],$model['make_name'].' '.$name,$model['model_aliases']] as $alias) {
      $key=norm_code($alias);
      if (mb_strlen($key)>2) $models[$key][$model['model_id']]=$model;
    }
  }
  return $models;
}

function catalog_inferred_models(string $label,string $value): array {
  if (!product_vehicle_model_label($label) && product_spec_label_key($label)!=='маркаавтомобиля') return [];
  $index=catalog_compat_model_index();
  $found=[];
  foreach (list_split($value) as $token) {
    $matches=$index[norm_code($token)] ?? [];
    if (count($matches)===1) $found[array_key_first($matches)]=reset($matches);
  }
  return $found;
}

function catalog_product_inferred_models(array $product): array {
  $values=$product['attrs'] ?? [];
  $fields=product_spec_fields();
  static $types=[];
  $hasModel=trim((string)($values[PRODUCT_VEHICLE_MODEL] ?? ''))!=='';
  $found=[];
  foreach ($values as $code=>$value) {
    $field=$fields[$code] ?? null;
    if (!$field) continue;
    $kind=$types[$field['name']] ??= product_spec_label_key($field['name']);
    if (!in_array($kind,['модель','модельавтомобиля','маркаавтомобиля'],true)) continue;
    if ($hasModel && $code!==PRODUCT_VEHICLE_MODEL && $kind!=='маркаавтомобиля') continue;
    $found+=catalog_inferred_models($field['name'],(string)$value);
  }
  return $found;
}

function catalog_append_inferred_compat(array &$product,array $models): void {
  if (!$models) return;
  $known=array_column($product['compat'],'model_id');
  foreach ($models as $model) if (!in_array($model['model_id'],$known)) {
    $product['compat'][]=compat_row_norm($model+['year_from'=>null,'year_to'=>null,'bodies'=>'','engines'=>'','note'=>'По данным маркетплейса','inferred'=>true]);
  }
}

/** Explicit compatibility from a linked seller card, resolved against the site's vehicle catalogue. */
function catalog_marketplace_compat(array $attributes): array {
  $fits = [];
  $index = catalog_compat_model_index();
  static $keys=[];
  foreach ($attributes as $label => $values) {
    if (!in_array($keys[$label] ??= product_spec_label_key($label), [
      'модельавтомобиля', 'маркаимодельавтомобиля', 'маркаавтомобиля', 'совместимыеавтомобили', 'совместимостьсавтомобилями',
    ], true)) continue;
    foreach (mp_fact_values($values) as $value) foreach (list_split($value) as $token) {
      $from = $to = null;
      if (preg_match('~^(.+?)\s*[ (]+((?:19|20)[0-9]{2})(?:\s*[-–—]\s*((?:19|20)[0-9]{2}))?[ )]*$~uD', $token, $m)) {
        $token = trim($m[1]);
        $from = (int)$m[2];
        $to = (int)($m[3] ?? $m[2]);
        if ($from > $to) continue;
      }
      $models = $index[norm_code($token)] ?? [];
      if (count($models) !== 1) continue;
      $model = reset($models);
      $key = $model['model_id'] . ':' . $from . ':' . $to;
      $fits[$key] = compat_row_norm($model + [
        'year_from' => $from, 'year_to' => $to, 'inferred' => true, 'note' => 'Из карточки маркетплейса',
      ]) + ['marketplace_compat' => true];
    }
  }
  $dated = [];
  foreach ($fits as $fit) if ($fit['year_from']) $dated[$fit['model_id']] = true;
  return array_filter($fits, static fn($fit) => $fit['year_from'] || empty($dated[$fit['model_id']]));
}

/** Общие для поиска и каталога характеристики, коды, модели и применимость. */
function catalog_fill_search_fields(array &$list, bool $compatibility): void {
  if (!$list) return;
  $ids=implode(',',array_map('intval',array_keys($list)));
  $attrs = attributes_all();
  $oemAttrs=[];
  foreach ($attrs as $attrId=>$at) {
    if (preg_match('~(?:[oо][eеэ][mм]|оригинальн.*номер|номер.*оригинал|кросс.*номер)~iu',$at['name'])) $oemAttrs[$attrId]=true;
  }
  foreach (q("SELECT * FROM product_attrs WHERE product_id IN ($ids)") as $a) {
    if (!isset($attrs[$a['attribute_id']])) continue;
    $at = $attrs[$a['attribute_id']];
    if (isset($oemAttrs[$a['attribute_id']])) {
      $text=(string)($a['value_text'] ?? $a['value_num'] ?? '');
      foreach(list_split($text) as $code) $list[$a['product_id']]['oem_norm'].=' '.norm_code($code);
    }
    $list[$a['product_id']]['attrs'][$at['code']] = $a['value_num'] !== null ? (float)$a['value_num'] : $a['value_text'];
  }
  if ($compatibility) {
    foreach (q("SELECT c.*, m.name AS model_name, m.slug AS model_slug, m.aliases AS model_aliases, mk.name AS make_name, mk.slug AS make_slug, mk.aliases AS make_aliases
        FROM compat c JOIN models m ON m.id = c.model_id JOIN makes mk ON mk.id = m.make_id WHERE c.product_id IN ($ids) ORDER BY c.sort, c.id") as $c) {
      $list[$c['product_id']]['compat'][] = compat_row_norm($c);
    }
    $unmapped = array_keys(array_filter($list, static fn($entry) => !$entry['compat']));
    $marketplaceFits = [];
    if ($unmapped) {
      $fitIds = implode(',', $unmapped);
      foreach (q("SELECT c.product_id, json_extract(c.payload,'$.attributes') AS attrs
        FROM mp_product_content c JOIN mp_product_ids i
        ON i.product_id=c.product_id AND i.market=c.market AND i.external_id=c.external_id AND i.retired=0
        WHERE c.product_id IN ($fitIds)") as $source) {
        $fits = catalog_marketplace_compat(json_decode($source['attrs'] ?? '', true) ?: []);
        if ($fits) $marketplaceFits[$source['product_id']] = ($marketplaceFits[$source['product_id']] ?? []) + $fits;
      }
    }
    foreach ($list as $id => &$entry) {
      if (isset($marketplaceFits[$id])) $entry['compat'] = array_values($marketplaceFits[$id]);
      else catalog_append_inferred_compat($entry, catalog_product_inferred_models($entry));
    }
    unset($entry);
  }
}

/** Одинаковый расчёт для витрины, выгрузки и короткого списка проблем в админке. */
function catalog_fill_offers(array &$list, bool $withSales = true): void {
  product_links_load($list);
  $savedPrices = setting_raw('mp_display_prices') ?: [];
  $manual=array_flip(array_column(q_all("SELECT substr(key,14) AS id FROM settings WHERE key LIKE 'manual_price.%' AND value='true'"),'id'));
  $salesByListing=$withSales ? (setting_raw('wb_sales_by_listing') ?: []) : [];
  $discounts = mp_discount_rules();
  $defaultDiscount = mp_discount_default();
  $manualMarketPrices = mp_manual_price_rows(array_keys($list));
  foreach ($list as &$entry) {
    if ($withSales) $entry['market_sales']=$salesByListing[mp_wb_product_nm($entry)] ?? 0;
    $manualPrices = $manualMarketPrices[$entry['id']] ?? [];
    $entry['manual_price']=isset($manual[$entry['id']]);
    $rule = $discounts[$entry['id']] ?? $defaultDiscount;
    $source = mp_offer_source($rule, $entry['manual_price']);
    $inputs = mp_calculation_inputs($savedPrices, $entry, $manualPrices, $rule);
    $entry['site_offer'] = mp_calculate_offer($inputs, $source, $rule);
    $entry['price_from'] = $entry['site_offer']['current'] ?? null;
  }
  unset($entry);
}

/** Все опубликованные товары с характеристиками, фото и совместимостью — каталог небольшой, фильтруем в памяти */
function products_all($includeHidden = false, bool $refresh = false, ?array $only = null, bool $compatibility = true) {
  static $cache = [];
  static $linkRevision = 0;
  if ($linkRevision!==($GLOBALS['avito_link_revision']??0)) {
    $cache=[];
    $linkRevision=$GLOBALS['avito_link_revision']??0;
  }
  if ($refresh) { $cache = []; categories_all(false, true); brands_all(false, true); attributes_all(true); product_spec_fields(true); }
  $k = $compatibility ? (int)$includeHidden : 2 + (int)$includeHidden;
  if ($only !== null) {
    $only = array_values(array_unique(array_filter(array_map('intval', $only), fn($id) => $id > 0)));
    if (!$only) return [];
    if (isset($cache[$k])) return array_intersect_key($cache[$k], array_flip($only));
  } elseif (isset($cache[$k])) return $cache[$k];
  // Only the complete public catalogue, never drafts, filtered queries or uncommitted rows.
  $disk = !empty($GLOBALS['public_catalog_cache']) && !$includeHidden && !$refresh && $only===null &&
    $compatibility && !defined('AVTOM_AUDIT_DB') && !db()->inTransaction();
  if ($disk) {
    $version = static fn()=> APP_VERSION.'|'.q_val('SELECT token FROM catalog_generation WHERE id=2');
    $generation=$version();
    $path=cfg('data_dir').'/public-catalog.json';
    $read=static function (string $generation) use ($path): ?array {
      $fp=@fopen($path,'rb');
      if (!$fp) return null;
      try {
        if (fgets($fp,128)!==$generation."\n") return null;
        $data=json_decode(stream_get_contents($fp),true);
        if (!is_array($data)) return null;
        foreach(q('SELECT id,views FROM products') as $v) if(isset($data[$v['id']])) $data[$v['id']]['views']=$v['views'];
        // Avito status changes do not invalidate the full public catalogue.
        mp_avito_filter_links($data);
        return $data;
      } finally { fclose($fp); }
    };
    $hit=$read($generation);
    if ($hit!==null) return $cache[$k]=$hit;
    // A single worker warms a cold catalogue. The local file handle closes on return or exception.
    $lock=@fopen($path.'.lock','c');
    if ($lock && flock($lock,LOCK_EX)) {
      $generation=$version();
      $hit=$read($generation);
      if ($hit!==null) return $cache[$k]=$hit;
    }
  }
  $where = [];
  if (!$includeHidden) $where[] = 'published = 1 AND NOT EXISTS (SELECT 1 FROM categories c WHERE c.id=products.category_id AND c.published=0)';
  if ($only !== null) $where[] = 'id IN (' . implode(',', $only) . ')';
  $rows = q('SELECT * FROM products ' . ($where ? 'WHERE ' . implode(' AND ', $where) . ' ' : '') . 'ORDER BY sort, id');
  $list = [];
  foreach ($rows as $r) { $r['attrs'] = []; $r['photos'] = []; $r['compat'] = []; $list[$r['id']] = $r; }
  if (!$list) { if ($only === null) $cache[$k] = []; return []; }
  $ids = implode(',', array_map('intval', array_keys($list)));
  catalog_fill_search_fields($list,$compatibility);
  catalog_fill_offers($list);
  foreach (q("SELECT pp.product_id, pp.alt, ph.* FROM product_photos pp JOIN photos ph ON ph.id = pp.photo_id WHERE pp.product_id IN ($ids) ORDER BY pp.sort, ph.id") as $p) {
    $list[$p['product_id']]['photos'][] = ['id' => (int)$p['id'], 'file' => $p['file'], 'ext' => $p['ext'], 'w' => $p['w'], 'h' => $p['h'], 'alt' => $p['alt']];
  }
  foreach(q_all("SELECT key,value FROM settings WHERE key GLOB 'row_stock.*'") as $item) {
    $id=(int)substr($item['key'],10);
    $value=json_decode($item['value'],true);
    if(isset($list[$id]) && $value!=='') {
      $list[$id]['stock_text']=$value;
      $list[$id]['stock']=(is_numeric($value) && (int)$value===0) ? 'order' : 'in';
    }
  }
  if ($disk && $version()===$generation) {
    $json=json_encode($list,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
    if ($json!==false && ($tmp=@tempnam(cfg('data_dir'),'public-'))) {
      if (@file_put_contents($tmp,$generation."\n".$json)===strlen($generation)+1+strlen($json)) @rename($tmp,$path);
      if (is_file($tmp)) @unlink($tmp);
    }
  }
  // Only cache raw links on disk. An unconfirmed ad can become active again.
  mp_avito_filter_links($list);
  if ($only === null) $cache[$k] = $list;
  return $list;
}
function compat_row_norm($c) {
  return [
    'inferred'=>!empty($c['inferred']), 'model_id' => (int)$c['model_id'], 'make' => $c['make_slug'], 'make_name' => $c['make_name'], 'model' => $c['model_slug'], 'model_name' => $c['model_name'],
    'year_from' => $c['year_from'] ? (int)$c['year_from'] : null, 'year_to' => $c['year_to'] ? (int)$c['year_to'] : null,
    'bodies' => list_split($c['bodies'] ?? ''), 'engines' => list_split($c['engines'] ?? ''), 'note' => $c['note'] ?? '',
    'make_aliases' => $c['make_aliases'] ?? '', 'model_aliases' => $c['model_aliases'] ?? '',
  ];
}
function list_split($s) { return array_values(array_filter(array_map('trim', preg_split('~[,;]+~', (string)$s)), 'strlen')); }

function product_by_slug($slug) {
  $id = q_val('SELECT id FROM products WHERE slug = ?', [$slug]);
  if (!$id) return null;
  $preview = preview_mode() && admin_can('products');
  $all = products_all($preview);
  $p = $all[$id] ?? null;
  if (!$p) return null;
  if ($preview) {
    $d = draft_get('product', $id);
    if ($d) $p = product_from_draft($p, $d);
    return $p;
  }
  return $p['published'] ? $p : null;
}

function product_rating_override($value): ?float {
  if ($value === null) return null;
  if (!is_string($value) && !is_int($value) && !is_float($value)) {
    throw new DomainException('Укажите оценку от 0 до 5 или оставьте поле пустым для автоматической оценки.');
  }
  $value = str_replace(',', '.', trim((string)$value));
  if ($value === '') return null;
  if (!preg_match('~^[0-5](?:\.\d{1,2})?$~D',$value) || (float)$value>5) {
    throw new DomainException('Укажите оценку от 0 до 5, до двух знаков после точки.');
  }
  return (float)$value;
}

function product_rating_label($value): string {
  if ($value === null) return 'Авто';
  $label = rtrim(number_format($value,2,'.',''),'0');
  return str_ends_with($label,'.') ? $label.'0' : $label;
}

/** Товар в виде для витрины из данных черновика (предпросмотр) */
function product_from_draft($p, $d) {
  foreach (['name', 'sku', 'short', 'description', 'oem', 'analogs', 'kit', 'wb_url', 'ozon_url', 'avito_url', 'cert_no', 'cert_url', 'delivery', 'price_from', 'stock', 'badge', 'seo_title', 'seo_desc', 'rating_override', 'market_order', 'spec_public'] as $f) if (array_key_exists($f, $d)) $p[$f] = $d[$f];
  if (isset($d['links']) && is_array($d['links'])) $p['links'] = array_filter($d['links'], fn($u) => trim((string)$u) !== '');
  if (isset($d['category_id'])) $p['category_id'] = $d['category_id'];
  if (isset($d['brand_id'])) $p['brand_id'] = $d['brand_id'];
  if (isset($d['attrs'])) {
    $p['attrs'] = [];
    $fieldTypes=array_column(attributes_all(),'type','code');
    foreach ($d['attrs'] as $code=>$v) if ($v!=='' && $v!==null) {
      $p['attrs'][$code]=($fieldTypes[$code] ?? '')==='number' && is_numeric($v) ? (float)$v : $v;
    }
  }
  if (isset($d['photos'])) {
    $p['photos'] = [];
    foreach ($d['photos'] as $ph) { $r = photo_row($ph['id']); if ($r) $p['photos'][] = ['id' => (int)$r['id'], 'file' => $r['file'], 'ext' => $r['ext'], 'w' => $r['w'], 'h' => $r['h'], 'alt' => $ph['alt'] ?? '']; }
  }
  if (isset($d['compat'])) {
    $p['compat'] = [];
    foreach ($d['compat'] as $c) {
      $m = q_one('SELECT m.*, mk.name AS make_name, mk.slug AS make_slug, mk.aliases AS make_aliases FROM models m JOIN makes mk ON mk.id = m.make_id WHERE m.id = ?', [(int)$c['model_id']]);
      if (!$m) continue;
      $p['compat'][] = compat_row_norm(['model_id' => $m['id'], 'model_name' => $m['name'], 'model_slug' => $m['slug'], 'model_aliases' => $m['aliases'], 'make_name' => $m['make_name'], 'make_slug' => $m['make_slug'], 'make_aliases' => $m['make_aliases'],
        'year_from' => $c['year_from'] ?? null, 'year_to' => $c['year_to'] ?? null, 'bodies' => $c['bodies'] ?? '', 'engines' => $c['engines'] ?? '', 'note' => $c['note'] ?? '']);
    }
  }
  catalog_append_inferred_compat($p,catalog_product_inferred_models($p));
  $one=[$p['id']=>$p];
  mp_avito_filter_links($one);
  return $one[$p['id']];
}

function product_url($p) { return '/product/' . $p['slug']; }
function product_photo($p, $i = 0) { return product_gallery_sources($p['photos'] ?? [])[$i] ?? null; }
/** The original import section can cover both panels. Only use an explicit, unambiguous fit on the storefront. */
function storefront_strut_sections(): array {
  static $map;
  if (isset($map)) return $map;
  $choices = [];
  foreach (categories_all() as $c) {
    if (catalog_group_for($c) !== 'struts') continue;
    if (preg_match('~^газовые упоры (капота|багажника)$~uD', search_norm($c['name']), $match)) {
      $choices[$match[1]][] = $c;
    }
  }
  $map = [];
  foreach ($choices as $part=>$candidates) if (count($candidates) === 1) $map[$part] = $candidates[0];
  return $map;
}

function storefront_category(array $p): ?array {
  $original = product_category($p);
  if (!$original || catalog_group_for($original) !== 'struts') return $original;
  $sections = storefront_strut_sections();
  if (count($sections) !== 2 || !in_array($original['id'], array_column($sections, 'id'), true)) return $original;
  $title = search_norm($p['name']);
  if (!preg_match('~^(?:газов[а-я]+ )?(?:амортизатор[ы]?|упор[ы]?|газлифт[ы]?) (?:крышки )?(капота|багажника)(?: |$)~u', $title, $match)
      || (str_contains($title, 'капот') && str_contains($title, 'багажник'))) return $original;
  return $sections[$match[1]];
}

function product_category($p) { $c = categories_all(false); return $c[$p['category_id']] ?? null; }
function product_brand($p) { $b = brands_all(false); return $b[$p['brand_id']] ?? null; }
function stock_label($s) { return ['in' => 'В наличии', 'order' => 'Под заказ', 'request' => 'Наличие по запросу'][$s] ?? 'Наличие по запросу'; }

/** Короткая строка совместимости для карточки: «Ford Focus II · 2004–2011 · седан» */
function compat_short($p, $max = 2) {
  $parts = [];
  foreach ($p['compat'] as $c) {
    $s = $c['make_name'] . ' ' . $c['model_name'];
    $key = $s;
    if (isset($parts[$key])) continue;
    $y = years_label($c['year_from'], $c['year_to']);
    $parts[$key] = $s . ($y ? ' · ' . $y : '');
  }
  $vals = array_values($parts);
  $more = count($vals) - $max;
  $out = implode(', ', array_slice($vals, 0, $max));
  if ($more > 0) $out .= ' и ещё ' . $more . ' ' . plural($more, 'модель', 'модели', 'моделей');
  return $out;
}
function years_label($f, $t) {
  if ($f && $t) return $f == $t ? (string)$f : $f . '–' . $t;
  if ($f) return 'с ' . $f;
  if ($t) return 'до ' . $t;
  return '';
}
function compat_makes($p) { return array_values(array_unique(array_map(fn($c) => $c['make_name'], $p['compat']))); }

/* ================= подбор по автомобилю ================= */

/** Дерево марок и моделей, по которым есть опубликованные товары. Для выпадающих списков подбора. */
function car_tree() {
  static $tree = null;
  if ($tree !== null) return $tree;
  $makes = [];
  foreach (products_all() as $p) foreach ($p['compat'] as $c) {
    $mk = &$makes[$c['make']];
    if (!$mk) $mk = ['slug' => $c['make'], 'name' => $c['make_name'], 'models' => []];
    $md = &$mk['models'][$c['model']];
    if (!$md) $md = ['slug' => $c['model'], 'name' => $c['model_name'], 'yf' => null, 'yt' => null, 'bodies' => [], 'engines' => [], 'n' => 0];
    $md['n']++;
    if ($c['year_from'] && (!$md['yf'] || $c['year_from'] < $md['yf'])) $md['yf'] = $c['year_from'];
    if ($c['year_to'] && (!$md['yt'] || $c['year_to'] > $md['yt'])) $md['yt'] = $c['year_to'];
    $md['bodies'] = array_values(array_unique(array_merge($md['bodies'], $c['bodies'])));
    $md['engines'] = array_values(array_unique(array_merge($md['engines'], $c['engines'])));
    unset($mk, $md);
  }
  uasort($makes, fn($a, $b) => strcmp($a['name'], $b['name']));
  foreach ($makes as &$m) {
    uasort($m['models'], fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    foreach ($m['models'] as &$md) { sort($md['engines'], SORT_NATURAL); $order = site('bodies'); usort($md['bodies'], fn($a, $b) => body_rank($a, $order) <=> body_rank($b, $order)); }
    unset($md);
    $m['models'] = array_values($m['models']);
  }
  unset($m);
  return $tree = array_values($makes);
}
function body_rank($b, $order) { $i = array_search($b, $order, true); return $i === false ? 99 : $i; }
function car_tree_find($make, $model = null) {
  foreach (car_tree() as $mk) if ($mk['slug'] === $make) {
    if ($model === null) return $mk;
    foreach ($mk['models'] as $md) if ($md['slug'] === $model) return ['make' => $mk, 'model' => $md];
  }
  return null;
}

/** Автомобиль из параметров запроса */
function car_from_query($src = null) {
  $src = $src ?? $_GET;
  $car = [
    'make' => preg_replace('~[^a-z0-9-]~', '', (string)($src['make'] ?? '')),
    'model' => preg_replace('~[^a-z0-9-]~', '', (string)($src['model'] ?? '')),
    'year' => (int)($src['year'] ?? 0) ?: null,
    'body' => trim(mb_substr((string)($src['body'] ?? ''), 0, 40)),
    'engine' => trim(mb_substr((string)($src['engine'] ?? ''), 0, 20)),
  ];
  if (!$car['make']) return null;
  $f = car_tree_find($car['make']);
  if (!$f) return null;
  $car['make_name'] = $f['name'];
  $car['model_name'] = '';
  if ($car['model']) {
    $m = car_tree_find($car['make'], $car['model']);
    if ($m) $car['model_name'] = $m['model']['name']; else $car['model'] = '';
  }
  return $car;
}
function car_label($car) {
  if (!$car) return '';
  $s = trim($car['make_name'] . ' ' . ($car['model_name'] ?? ''));
  $extra = array_filter([$car['year'] ?? null, $car['body'] ? mb_strtolower($car['body']) : '', $car['engine'] ? $car['engine'] . ' л' : '']);
  return $s . ($extra ? ' · ' . implode(' · ', $extra) : '');
}

/**
 * Совместимость товара с автомобилем:
 * 'yes' — подходит по всем указанным параметрам; 'check' — модель совпала, но данных о кузове, годе или двигателе недостаточно;
 * 'no' — не подходит.
 */
function compat_match($p, $car) {
  if (!$car) return 'yes';
  $best = 'no';
  // кузов и двигатель важны, только если производитель указывает их хотя бы в одной строке совместимости этого товара
  $bodiesMatter = (bool)array_filter($p['compat'], fn($c) => $c['bodies']);
  $enginesMatter = (bool)array_filter($p['compat'], fn($c) => $c['engines']);
  foreach ($p['compat'] as $c) {
    if ($c['make'] !== $car['make']) continue;
    if ($car['model'] && $c['model'] !== $car['model']) continue;
    $state = !empty($c['inferred']) ? 'check' : 'yes';
    if ($car['year']) {
      if (!$c['year_from'] && !$c['year_to']) $state = 'check';
      elseif (($c['year_from'] && $car['year'] < $c['year_from']) || ($c['year_to'] && $car['year'] > $c['year_to'])) continue;
    }
    if ($car['body'] && $bodiesMatter) {
      if (!$c['bodies']) $state = 'check';
      elseif (!in_array(mb_strtolower($car['body']), array_map('mb_strtolower', $c['bodies']), true)) continue;
    }
    if ($car['engine'] && $enginesMatter) {
      if (!$c['engines']) $state = 'check';
      elseif (!in_array(engine_norm($car['engine']), array_map('engine_norm', $c['engines']), true)) continue;
    }
    if ($state === 'yes') return 'yes';
    $best = 'check';
  }
  return $best;
}
function engine_norm($e) { return str_replace(',', '.', preg_replace('~[^0-9.,]~', '', (string)$e)); }

/* ================= выдача с фильтрами ================= */

/**
 * Параметры фильтра из запроса: cat, brand[], make/model/year/body/engine, a[код][min|max], sort, view, q.
 */
function filters_from_query() {
  $f = [
    'brand' => array_values(array_filter(array_map(fn($s) => preg_replace('~[^a-z0-9-]~', '', (string)$s), (array)($_GET['brand'] ?? [])))),
    'car' => car_from_query(),
    'a' => [],
    'sort' => in_array($_GET['sort'] ?? '', ['popular', 'name', 'new', 'price'], true) ? $_GET['sort'] : 'popular',
    'view' => ($_GET['view'] ?? '') === 'list' ? 'list' : 'grid',
    'q' => trim(mb_substr((string)($_GET['q'] ?? ''), 0, 160)),
  ];
  foreach ((array)($_GET['a'] ?? []) as $code => $r) {
    if (!is_array($r) || !attribute_by_code((string)$code)) continue;
    $min = isset($r['min']) && $r['min'] !== '' ? (float)str_replace(',', '.', $r['min']) : null;
    $max = isset($r['max']) && $r['max'] !== '' ? (float)str_replace(',', '.', $r['max']) : null;
    if ($min !== null || $max !== null) $f['a'][$code] = ['min' => $min, 'max' => $max];
  }
  $f['store']=is_string($_GET['store'] ?? null) ? $_GET['store'] : '';
  return $f;
}

/** Подсказки для поля «Название детали»: типы деталей из названий товаров раздела (до слов «для», марки) */
function name_suggestions($catId = null) {
  $out = [];
  foreach (products_all() as $p) {
    if (!catalog_category_matches($catId,$p)) continue;
    $t = trim(preg_split('~\s+(для|[A-Z][A-Za-z-]+)\b~u', $p['name'])[0]);
    if ($t !== '' && mb_strlen($t) > 3) $out[mb_strtolower($t)] = $t;
  }
  foreach (categories_visible() as $c) if (!$catId || $c['id'] == $catId) $out[mb_strtolower($c['name'])] = $c['name'];
  ksort($out);
  return array_slice(array_values($out), 0, 40);
}

/** Общие ограничения выдачи и подсказок из других разделов. Сохраняет ключи по ID. */
function catalog_filter_products(array $products, array $f): array {
  $brands = brands_all();
  $items = [];
  foreach ($products as $p) {
    if (!empty($f['store']) && empty($p['links'][$f['store']])) continue;
    if ($f['brand']) { $b = $brands[$p['brand_id']] ?? null; if (!$b || !in_array($b['slug'], $f['brand'], true)) continue; }
    $ok = true;
    foreach ($f['a'] as $code => $r) {
      $v = $p['attrs'][$code] ?? null;
      if (!is_numeric($v)) { $ok = false; break; }
      if ($r['min'] !== null && $v < $r['min']) { $ok = false; break; }
      if ($r['max'] !== null && $v > $r['max']) { $ok = false; break; }
    }
    if (!$ok) continue;
    $m = compat_match($p, $f['car']);
    if ($m === 'no') continue;
    $p['match'] = $f['car'] ? $m : null;
    $items[$p['id']] = $p;
  }
  return $items;
}

/** Применяет фильтры. Возвращает ['items' => [...товар + match], 'facets' => ...] */
function catalog_query($catId, $f, $suggestions = false, $needFacets = true) {
  $all = products_all();
  if ($catId === 'struts' || isset($f['a']['length']) || isset($f['a']['force'])) {
    foreach (catalog_strut_measurements() as $id => $sizes) {
      $all[$id]['attrs'] = $sizes + $all[$id]['attrs'];
    }
  }
  $base = array_filter($all, fn($p) => catalog_category_matches($catId,$p));
  $section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
  $sub = $catId ? (catalog_sections($catId)[$section] ?? null) : null;
  if ($sub) $base = array_filter($base, fn($p) => (int)(storefront_category($p)['id'] ?? 0) === (int)$sub['id']);
  $scope = $base;
  $used=$f['q']; $kind='exact';
  if ($f['q'] !== '') {
    [$ids,$used,$kind] = search_resolve($f['q'], false, $base);
    $base = array_intersect_key($base, array_flip($ids));
  }
  $items = catalog_filter_products($base, $f);
  usort($items, function ($a, $b) use ($f) {
    if ($f['car'] && $a['match'] !== $b['match']) return $a['match'] === 'yes' ? -1 : 1;
    if ($f['sort'] === 'name') return strnatcasecmp($a['name'], $b['name']);
    if ($f['sort'] === 'price') return [$a['price_from'] ?: INF, $a['id']] <=> [$b['price_from'] ?: INF, $b['id']];
    if ($f['sort'] === 'new') return $b['id'] <=> $a['id'];
    return [empty($a['price_from']), -($a['market_sales'] ?? 0), $a['sort'],$a['id']] <=> [empty($b['price_from']), -($b['market_sales'] ?? 0), $b['sort'],$b['id']];
  });
  $elsewhere = [];
  // Точное совпадение в другом разделе заменяет похожие товары и в выдаче, и в счётчике.
  if ($catId && $f['q'] !== '' && (($suggestions && !$items) || ($items && $kind === 'fuzzy'))) {
    $outside = catalog_filter_products(array_diff_key($all, $scope), $f);
    [$matches,$searched,$matchedBy] = search_resolve($f['q'], false, $outside);
    if ($matches && (!$items || $matchedBy !== 'fuzzy')) {
      if ($suggestions) {
        foreach (array_slice($matches, 0, 4) as $id) $elsewhere[$id] = $outside[$id];
      }
      $items=[]; $used=$searched; $kind=$matchedBy;
    }
  }
  return ['items'=>$items, 'facets'=>$needFacets ? catalog_facets($base) : [], 'elsewhere'=>$elsewhere, 'searched'=>$used, 'matchedBy'=>$kind];
}

/** Доступные значения фильтров в пределах категории */
function popular_products(array $products,int $limit): array {
  $recent=array_column(q_all('SELECT product_id,SUM(n) AS total FROM clicks WHERE day>=? GROUP BY product_id',[date('Y-m-d',strtotime('-29 days'))]),'total','product_id');
  $products=array_values($products);
  usort($products,fn($a,$b)=>[
      -(int)($a['market_sales'] ?? 0), -(int)($recent[$a['id']] ?? 0), -(int)$a['views'], $a['sort'], $a['id']
    ]<=>[
      -(int)($b['market_sales'] ?? 0), -(int)($recent[$b['id']] ?? 0), -(int)$b['views'], $b['sort'], $b['id']
    ]);
  return array_slice($products,0,$limit);
}

function catalog_facets($products) {
  $brands = brands_all();
  $fb = []; $fa = [];
  $attrs = [];
  foreach (attributes_all() as $attribute) {
    if ($attribute['filter'] && !product_spec_internal($attribute)) $attrs[$attribute['code']]=$attribute;
  }
  foreach ($products as $p) {
    if (isset($brands[$p['brand_id']])) { $b = $brands[$p['brand_id']]; $fb[$b['slug']] = ['name' => $b['name'], 'n' => ($fb[$b['slug']]['n'] ?? 0) + 1]; }
    foreach ($p['attrs'] as $code => $v) {
      if (!is_numeric($v)) continue;
      $a = $attrs[$code] ?? null;
      if (!$a) continue;
      $fa[$code] = $fa[$code] ?? ['name' => $a['name'], 'unit' => $a['unit'], 'min' => $v, 'max' => $v, 'sort' => $a['sort']];
      $fa[$code]['min'] = min($fa[$code]['min'], $v);
      $fa[$code]['max'] = max($fa[$code]['max'], $v);
    }
  }
  uasort($fa, fn($x, $y) => $x['sort'] <=> $y['sort']);
  return ['brands' => $fb, 'attrs' => $fa];
}

/* ================= поиск ================= */

function search_norm($s) {
  $s = mb_strtolower((string)$s);
  $s = str_replace('ё', 'е', $s);
  $s = preg_replace('~[^\p{L}\p{N}]+~u', ' ', $s);
  $roman = ['i' => '1', 'ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5', 'vi' => '6'];
  $t = array_map(fn($w) => $roman[$w] ?? $w, preg_split('~\s+~', trim($s)));
  return implode(' ', array_filter($t, 'strlen'));
}
function product_search_text($p, bool $description = false) {
  static $cache = [];
  $key=$p['id'].':'.(int)$description;
  return $cache[$key] ??= product_search_normalized($p,$description);
}

function product_search_normalized(array $p, bool $description): string {
  $parts = [$p['name'], $p['sku'], $p['oem'], $p['short'], $p['analogs'] ?? ''];
  $b = product_brand($p); if ($b) $parts[] = $b['name'];
  $c = product_category($p); if ($c) $parts[] = $c['name'];
  foreach ($p['compat'] as $x) array_push($parts, $x['make_name'], $x['model_name'], $x['make_aliases'], $x['model_aliases'], implode(' ', $x['bodies']));
  if ($description) {
    $parts[]=strip_tags(mb_substr((string)($p['description'] ?? ''),0,8000));
    $parts[]=$p['kit'] ?? '';
    foreach ($p['attrs'] ?? [] as $value) if (is_scalar($value)) $parts[]=$value;
  }
  return ' ' . search_norm(implode(' ', $parts)) . ' ';
}

function search_terms($text): array {
  static $stems=[];
  $unique=[];
  foreach (explode(' ',trim($text)) as $word) {
    if ($word==='' || in_array($word,['для','на','к','из','под','и','с','в','по','от','у','до'],true)) continue;
    $stem=$stems[$word] ??= preg_replace('~^(?<root>[а-я]{4,}?)(?:иями|ями|ами|ого|ему|ому|ыми|ими|ая|яя|ое|ее|ые|ие|ый|ий|ой|ом|ем|ах|ях|ов|ев|ы|и|а|я|у|ю|е|о)$~uD','$1',$word);
    $unique[$stem]=true;
  }
  return $unique;
}

function search_part_alias($text): string {
  return preg_replace('~(?:амортизатор[а-я]* (?:крышк[а-я]* )?багажник[а-я]*|газов[а-я]* упор[а-я]* (?:крышк[а-я]* )?багажник[а-я]*)~u','газов упор багажник',$text);
}

/** id товаров, подходящих под запрос: все слова запроса (начало слова) или совпадение кода артикула/номера */
function search_ids($q) {
  return search_resolve($q)[0];
}

/** Индекс для поиска в админке, включая черновики. Фото, ссылки, остатки и цены в поиск не входят. */
function catalog_admin_search_index(): array {
  $index=[];
  $ids=array_column(q_all('SELECT id FROM products ORDER BY sort,id'),'id');
  foreach (array_chunk($ids,300) as $chunk) {
    $where=implode(',',array_map('intval',$chunk));
    $list=[];
    foreach (q("SELECT id,name,sku,oem,oem_norm,short,analogs,brand_id,category_id,description,kit
        FROM products WHERE id IN ($where) ORDER BY sort,id") as $row) {
      $list[$row['id']]=$row+['attrs'=>[],'compat'=>[]];
    }
    catalog_fill_search_fields($list,true);
    foreach ($list as $p) {
      $full=product_search_normalized($p,true);
      // Store unique stems as words, not nested PHP arrays for thousands of long descriptions.
      $terms=array_keys(search_terms(search_part_alias($full)));
      $index[]=['id'=>$p['id'],'sku'=>$p['sku'],'oem_norm'=>$p['oem_norm'],
        '_title'=>search_norm($p['name']),'_brief'=>product_search_normalized($p,false),
        '_full'=>$full,'_terms'=>' '.implode(' ',$terms).' '];
    }
  }
  return $index;
}

/**
 * Поиск с поправками. Сначала ищем как написано. Если ничего нет — пробуем по очереди:
 * запрос, набранный не в той раскладке («egjh» → «упор», «ащкв» → «ford»), латиницу вместо кириллицы («upor», «bachok»)
 * и опечатку в одну-две буквы («уппр» → «упор»). Возвращает [id товаров, запрос, по которому нашли].
 */
function search_resolve($q, $includeHidden = false, ?array $pool = null) {
  $q = trim((string)$q);
  if ($q === '') return [[], $q, 'exact'];
  if ($includeHidden && $pool===null) {
    require_once APP_DIR.'/admin/list-cache.php';
    $pool=admin_list_cache('product-search','','catalog_admin_search_index');
  }
  $ids = search_exact($q,$includeHidden,$pool);
  if ($ids) return [$ids, $q, 'exact'];
  $variants=search_variants($q);
  foreach ($variants as $v) {
    if ($v === '' || search_norm($v) === search_norm($q)) continue;
    $ids = search_exact($v,$includeHidden,$pool);
    if ($ids) return [$ids, $v, 'fixed'];
  }
  $ids = search_fuzzy($q,$includeHidden,$pool);
  if ($ids) return [$ids, $q, 'fuzzy'];
  foreach ($variants as $v) if ($ids = search_fuzzy($v,$includeHidden,$pool)) return [$ids, $v, 'fuzzy'];
  return [[], $q, 'exact'];
}

function search_exact($q, $includeHidden = false, ?array $pool = null) {
  $qn = search_norm($q);
  $code = norm_code($q);
  if ($qn === '' && $code === '') return [];
  $terms=search_terms(search_part_alias(' '.$qn.' '));
  $partial=count($terms)===1 && mb_strlen($qn)>=3;
  $hits=[];
  foreach ($pool ?? products_all($includeHidden) as $p) {
    $sku=norm_code($p['sku']);
    $oem=$p['oem_norm'] ?? '';
    if (strlen($code)>=4 && ($sku===$code || in_array($code,explode(' ',$oem),true))) { $hits[$p['id']]=100; continue; }
    if (strlen($code)>=4 && (str_contains($sku,$code) || str_contains($oem,$code))) { $hits[$p['id']]=80; continue; }
    if (!$terms) continue;
    $title=$p['_title'] ?? search_norm($p['name']);
    $titleTerms=search_terms(search_part_alias($title));
    if (!array_diff_key($terms,$titleTerms)) { $hits[$p['id']]=str_contains($title,$qn)?60:50; continue; }
    $text=$p['_full'] ?? product_search_text($p,true);
    $prepared=$p['_terms'] ?? search_part_alias($text);
    $matches=true;
    foreach ($terms as $word=>$_) {
      // A stem is always a prefix. Only tokenize a public description if it could match.
      $needle=' '.$word.(isset($p['_terms'])?' ':'');
      if (!str_contains($prepared,$needle)) { $matches=false; break; }
    }
    if ($matches && !isset($p['_terms'])) $matches=!array_diff_key($terms,search_terms($prepared));
    if ($matches) $hits[$p['id']]=20+count(array_intersect_key($terms,$titleTerms));
    elseif ($partial && str_contains($text,' '.$qn)) $hits[$p['id']]=10;
  }
  arsort($hits,SORT_NUMERIC);
  return array_keys($hits);
}

/** Варианты запроса: другая раскладка клавиатуры и транслитерация */
function search_variants($q) {
  $en = 'qwertyuiop[]asdfghjkl;\'zxcvbnm,.`QWERTYUIOP{}ASDFGHJKL:"ZXCVBNM<>~';
  $ru = 'йцукенгшщзхъфывапролджэячсмитьбюёЙЦУКЕНГШЩЗХЪФЫВАПРОЛДЖЭЯЧСМИТЬБЮЁ';
  $enA = str_split($en); $ruA = mb_str_split($ru);
  $toRu = array_combine($enA, $ruA); $toEn = array_combine($ruA, $enA);
  $out = [];
  $out[] = strtr($q, $toRu);                       // набрали русское слово в английской раскладке
  $out[] = strtr($q, $toEn);                       // и наоборот
  $out[] = search_translit($q);
  $terms = [
    '~\b(?:амортизатор(?:ы)? кузовн\w*|газлифт\w*)\b~iu'=>'газовые упоры',
    '~\bрасширительн\w* резервуар\w*\b~iu'=>'расширительный бачок',
    '~\bвоздухан\w*\b~iu'=>'фильтр воздушный',
    '~\bмасляник\w*\b~iu'=>'фильтр масляный',
    '~\bручник\w*\b~iu'=>'стояночный тормоз',
  ];
  $out[] = preg_replace(array_keys($terms),array_values($terms),$q);                    // написали по-русски латиницей
  return array_values(array_unique(array_filter($out, fn($v) => $v !== $q)));
}
function search_translit($q) {
  $map = ['shch' => 'щ', 'sch' => 'щ', 'yo' => 'ё', 'zh' => 'ж', 'kh' => 'х', 'ts' => 'ц', 'ch' => 'ч', 'sh' => 'ш', 'yu' => 'ю', 'ya' => 'я', 'ye' => 'е',
    'a' => 'а', 'b' => 'б', 'v' => 'в', 'g' => 'г', 'd' => 'д', 'e' => 'е', 'z' => 'з', 'i' => 'и', 'y' => 'ы', 'j' => 'й', 'k' => 'к', 'l' => 'л', 'm' => 'м',
    'n' => 'н', 'o' => 'о', 'p' => 'п', 'r' => 'р', 's' => 'с', 't' => 'т', 'u' => 'у', 'f' => 'ф', 'h' => 'х', 'c' => 'к', 'w' => 'в', 'x' => 'кс', 'q' => 'к'];
  return strtr(mb_strtolower($q), $map);
}

/** Поиск с опечатками: каждое слово запроса (от 4 букв) может отличаться от слова товара на одну букву, длинное — на две */
function search_fuzzy($q, $includeHidden = false, ?array $pool = null) {
  $words = array_filter(explode(' ', search_norm($q)), fn($w) => mb_strlen($w) >= 3);
  if (!$words) return [];
  $ids = [];
  $memo = [];
  $lengths = array_map('mb_strlen',$words);
  $n=0;
  foreach ($pool ?? products_all($includeHidden) as $p) {
    $tw = array_filter(explode(' ', trim($p['_brief'] ?? product_search_text($p))), 'strlen');
    $ok = true;
    foreach ($words as $i=>$w) {
      $len = $lengths[$i]; $max = $len >= 7 ? 2 : ($len >= 4 ? 1 : 0);
      $found = false;
      foreach ($tw as $t) {
        if (str_starts_with($t,$w)) { $found=true; break; }
        if (!$max || mb_strlen($t)<$len-1) continue;
        $prefix=mb_substr($t,0,$len);
        if (!isset($memo[$w][$prefix])) {
          if (++$n>40000) { $memo=[]; $n=1; }
          $memo[$w][$prefix]=mb_levenshtein($w,$prefix)<=$max;
        }
        if ($memo[$w][$prefix]) { $found=true; break; }
      }
      if (!$found) { $ok = false; break; }
    }
    if ($ok) $ids[] = $p['id'];
  }
  return $ids;
}
function mb_levenshtein($a, $b) {
  $a = mb_str_split($a); $b = mb_str_split($b);
  $prev = range(0, count($b));
  foreach ($a as $i => $ca) {
    $cur = [$i + 1];
    foreach ($b as $j => $cb) $cur[] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($ca === $cb ? 0 : 1));
    $prev = $cur;
  }
  return end($prev);
}
function search_log($q, $n) {
  $q = mb_substr(search_norm($q), 0, 60);
  if ($q === '' || mb_strlen($q) < 2) return;
  try { q('INSERT INTO searches (day, q, results, n) VALUES (?, ?, ?, 1) ON CONFLICT(day, q) DO UPDATE SET n = n + 1, results = excluded.results', [date('Y-m-d'), $q, $n]); } catch (Throwable $e) {}
}

/** Похожие: та же категория, затем общие модели авто */
function related_products($p, $limit = 4) {
  $models = array_column($p['compat'], 'model');
  $scored = [];
  foreach (products_all() as $x) {
    if ($x['id'] == $p['id']) continue;
    $s = count(array_intersect($models, array_column($x['compat'], 'model'))) * 2 + ($x['category_id'] == $p['category_id'] ? 1 : 0);
    if ($s > 0) $scored[$x['id']] = [$s, $x];
  }
  uasort($scored, fn($a, $b) => $b[0] <=> $a[0]);
  return array_map(fn($v) => $v[1], array_slice($scored, 0, $limit, true));
}

/** Данные для корзины и сравнения (по id) */
function products_public_json($ids) {
  $all = products_all(only: $ids);
  $out = [];
  foreach ($ids as $id) {
    $p = $all[(int)$id] ?? null;
    if (!$p) continue;
    $p=shop_sale_view($p);
    $ph = product_photo($p);
    $attrs = [];
    $specKeys=[];
    foreach (attributes_all() as $a) {
      if (!isset($p['attrs'][$a['code']]) || !$a['in_card'] || product_spec_internal($a)) continue;
      $key=product_spec_key($a);
      if (isset($specKeys[$key])) continue;
      $specKeys[$key]=true;
      $attrs[] = [$a['name'], attr_value($a,$p['attrs'][$a['code']])];
    }
    $b = product_brand($p); $c = product_category($p);
    $out[] = [
      'id' => (int)$p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'url' => product_url($p),
      'img' => $ph ? img_url($ph, 400) : null, 'brand' => $b['name'] ?? '', 'category' => $c['name'] ?? '',
      'compat' => compat_short($p, 3), 'kit' => $p['kit'], 'stock' => stock_label($p['stock']), 'attrs' => $attrs,
      'mp' => mp_json($p),
      'oem' => $p['oem'], 'price' => $p['price_from'] ? shop_sale_price($p,$p['price_from']) : '',
    ];
  }
  return $out;
}
function attr_value($a, $v) {
  // коды и номера (ТН ВЭД, штрихкод) — как есть, без пробелов между разрядами
  if (is_numeric($v) && ($a['type'] !== 'number' || (!$a['unit'] && abs((float)$v) >= 100000))) $v = preg_match('~^-?\d+(\.0+)?$~', (string)$v) ? (string)(int)round((float)$v) : (string)$v;
  elseif (is_numeric($v)) $v = fmt_num($v);
  return $v . ($a['unit'] ? ' ' . $a['unit'] : '');
}
/** Название характеристики без двоеточия на конце («Вес:» → «Вес») */
function attr_name($a) { return preg_replace('~[\s:：]+$~u', '', trim((string)$a['name'])); }

// Older standalone catalog parsers may run without the commerce schema.
function product_package_installed():bool {
    if(!defined('DB_SCHEMA_VERSION')||DB_SCHEMA_VERSION<40)return false;
    static $installed;
    return $installed??=(bool)q_val("SELECT 1 FROM sqlite_master WHERE type='view' AND name='cm_package_parts'");
}
function product_package_active(int $id,bool $history=false):bool {
    if($id<=0||!product_package_installed())return false;
    return (bool)q_val($history
        ? 'SELECT 1 FROM cm_package WHERE product=? UNION ALL SELECT 1 FROM cm_package_item WHERE component=? LIMIT 1'
        : 'SELECT 1 FROM cm_package_parts WHERE product=? UNION ALL SELECT 1 FROM cm_package_parts WHERE component=? LIMIT 1',[$id,$id]);
}
function product_package_change(int $id,array $next):string {
    if(!product_package_active($id))return '';
    $old=q_one('SELECT sku,brand_id FROM products WHERE id=?',[$id]);
    foreach(['sku','brand_id'] as $field){
        if(array_key_exists($field,$next)&&(string)$old[$field]!==(string)$next[$field])
            return 'Товар участвует в складской сборке. Сначала измените состав в «Остатки → Комплекты», затем повторите смену артикула или бренда.';
    }
    return '';
}

/** Overlay the local sales offer after reading the catalog cache. Never change seller data. */
// The public checkout needs working email verification and an explicit canonical URL.
function shop_checkout_open():bool {
    if(cfg('dev')===true)return true;
    require_once APP_DIR.'/commerce/connections.php';
    $c=cm_effective_config();
    if(empty($c['storefront'])||empty($c['network'])||empty($c['mail'])||!defined('CM_CANONICAL')||!CM_CANONICAL)return false;
    $smtp=mail_conf();
    return !empty($smtp['host'])&&!empty($smtp['from']);
}
function shop_sale_reset():void {
    $GLOBALS['shop_stock_revision']=($GLOBALS['shop_stock_revision']??0)+1;
}
function shop_sale_view(array $p):array {
    if(defined('AVTOM_AUDIT_DB'))return $p;
    static $items,$loaded;
    if(!isset($items)||$loaded!==($GLOBALS['shop_stock_revision']??0)){
        $loaded=$GLOBALS['shop_stock_revision']??0;
        $source=product_package_installed()?'cm_sale_stock':'cm_stock';
        $items=array_column(q_all('SELECT product,qty,buffer,price FROM '.$source),null,'product');
    }
    $s=$items[$p['id']]??null;
    if(!$s)return $p;
    $available=max(0,$s['qty']-$s['buffer']);
    $p['stock']=$available?'in':'request';
    $p['stock_text']=$available?(string)$available:'В магазине нет в наличии';
    $p['local_qty']=$available;
    if($s['price']!==null){
        $p['price_from']=$s['price']/100;
        $p['site_offer']=['current'=>$p['price_from'],'base'=>$p['price_from'],'discount'=>0];
        $p['local_price']=$s['price'];
    }
    return $p;
}
function shop_sale_price(array $p,$value):string {
    if(!isset($p['local_price']))return fmt_price($value);
    return number_format($p['local_price']/100,$p['local_price']%100?2:0,',',' ').' ₽';
}
