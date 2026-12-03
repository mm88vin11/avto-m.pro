<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__ . '/marketplace.php';
require_once __DIR__ . '/mp_catalog_rules.php';

function mp_card_text($value) {
  $plain = preg_replace('~<(?:br\s*/?|/p)>~i', "\n", (string)$value);
  return trim(html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function mp_wb_content($token) {
  $base = cfg('wb_content_api') ?: 'https://content-api.wildberries.ru';
  foreach (mp_wb_cards($base, ['Authorization: ' . $token]) as $c) {
    $attrs = []; $photos = [];
    foreach ($c['characteristics'] ?? [] as $a) {
      $values = array_filter((array)($a['value'] ?? []), 'is_scalar');
      if (!empty($a['name']) && $values) $attrs[$a['name']] = implode(', ', $values);
    }
    foreach ($c['photos'] ?? [] as $p) $photos[] = $p['big'] ?? $p['c516x688'] ?? '';
    yield [$c['vendorCode'] ?? '', $c['description'] ?? '', $attrs, $photos, $c['title'] ?? '', $c['subjectName'] ?? '', !empty($c['nmID']) ? 'https://www.wildberries.ru/catalog/' . (int)$c['nmID'] . '/detail.aspx' : '', $c['brand'] ?? ''];
  }
}

function mp_ozon_content($cfg, $site, &$warnings) {
  $base = cfg('ozon_api') ?: 'https://api-seller.ozon.ru';
  $headers = ['Client-Id: ' . $cfg['ozon_client_id'], 'Api-Key: ' . $cfg['ozon_api_key']];
  $offers = mp_ozon_offers($base, $headers);
  $dict = [];
  foreach (array_chunk($offers, 100) as $chunk) {
    $response = mp_http('POST', $base . '/v4/product/info/attributes', $headers, ['filter' => ['offer_id' => $chunk, 'visibility' => 'ALL'], 'limit' => 100]);
    foreach ($response['result'] ?? [] as $c) {
      $category = (int)($c['description_category_id'] ?? 0);
      $type = (int)($c['type_id'] ?? 0);
      $key = "$category:$type";
      if (!isset($dict[$key])) {
        try {
          $r = mp_http('POST', $base . '/v1/description-category/attribute', $headers, ['description_category_id' => $category, 'type_id' => $type, 'language' => 'DEFAULT']);
          $dict[$key] = array_column($r['result'] ?? [], 'name', 'id');
        } catch (RuntimeException $e) {
          $dict[$key] = [];
          $warning = 'Ozon · названия характеристик (Description Category): ' . $e->getMessage();
          if (!in_array($warning, $warnings, true)) $warnings[] = $warning;
        }
      }
      $attrs = []; $description = '';
      foreach ($c['attributes'] ?? [] as $a) {
        $id = (int)$a['id'];
        $value = implode(', ', array_column($a['values'] ?? [], 'value'));
        if ($id === 4191) $description = $value;
        elseif (isset($dict[$key][$id]) && $value !== '' && !preg_match('~^\s*[\[{]|https?://~i', $value)) $attrs[$dict[$key][$id]] = $value;
      }
      $sku = $c['offer_id'];
      if ($description === '' && trim($site[norm_code($sku)]['description'] ?? '') === '') {
        $r = mp_http('POST', $base . '/v1/product/info/description', $headers, ['offer_id' => $sku]);
        $description = $r['result']['description'] ?? '';
      }
      $photos = array_merge((array)($c['primary_image'] ?? []), (array)($c['images'] ?? []));
      yield [$sku, $description, $attrs, $photos, $c['name'] ?? '', '', !empty($c['sku']) ? 'https://www.ozon.ru/product/' . (int)$c['sku'] . '/' : '', $attrs['Бренд'] ?? ''];
    }
  }
}

function mp_assign_brand($id,$brand) {
  $brand=trim($brand);
  if (!$brand || mb_strlen($brand)>100 || q_val('SELECT brand_id FROM products WHERE id=?',[$id])) return;
  $slug=slugify($brand);
  if (!$slug) return;
  q('INSERT OR IGNORE INTO brands(slug,name) VALUES (?,?)',[$slug,$brand]);
  q('UPDATE products SET brand_id=(SELECT id FROM brands WHERE slug=?) WHERE id=? AND brand_id IS NULL',[$slug,$id]);
}

function mp_fill_card(&$id, $sku, $title, $category, $source, $link, $description, $attrs, $urls, $brand='') {
  $urls = array_values(array_unique(array_filter($urls, 'mp_photo_url_ok')));
  $title = mp_card_text($title);
  if (!$id && !mp_is_auto_part($title, $category)) return ['excluded'];
  if (!$id && (!$urls || $title === '' || $sku === '')) return ['incomplete'];
  $changes = [];
  $db = db();
  $db->beginTransaction();
  try {
      if (!$id) {
        $catSlug = slugify($category ?: 'Товары маркетплейсов');
        q('INSERT OR IGNORE INTO categories(slug,name) VALUES (?,?)', [$catSlug, $category ?: 'Товары маркетплейсов']);
        $id = q_ins('products', ['sku'=>$sku, 'sku_norm'=>norm_code($sku), 'name'=>$title,
          'slug'=>substr(slugify($title),0,100) . '-' . substr(hash('sha256',$sku),0,14),
          'category_id'=>q_val('SELECT id FROM categories WHERE slug=?',[$catSlug]),
          'published'=>1, 'published_at'=>now(), 'created_at'=>now(), 'updated_at'=>now(),
          'sort'=>(int)q_val('SELECT MAX(sort) FROM products')+1]);
        $changes[] = 'created';
      }
      if (draft_info('product', $id)) { $db->rollBack(); return []; }
      mp_assign_brand($id,$brand);
      if ($link) {
        $code = $source === 'WB' ? 'wb' : 'ozon';
        $mp = q_val('SELECT id FROM marketplaces WHERE code=?',[$code]);
        if ($mp) {
          q('INSERT OR IGNORE INTO product_links(product_id,mp_id,url) VALUES(?,?,?)',[$id,$mp,$link]);
          q("UPDATE products SET {$code}_url=? WHERE id=? AND coalesce({$code}_url,'')=''",[$link,$id]);
        }
      }
      $description = mp_card_text($description);
      if ($description !== '' && q("UPDATE products SET description=? WHERE id=? AND trim(coalesce(description,''))=''", [$description,$id])->rowCount()) $changes[] = 'description';
      $known = [];
      foreach (q_all('SELECT * FROM attributes ORDER BY id') as $a) $known[mb_strtolower(trim($a['name']))] ??= $a;
      foreach ($attrs as $name => $raw) {
        $name = trim(strip_tags((string)$name)); $key = mb_strtolower($name); $value = mp_card_text($raw);
        if ($key === '' || $value === '' || mb_strlen($name)>200 || mb_strlen($value)>2000) continue;
        $a = $known[$key] ?? null;
        if (!$a) {
          $code = 'mp_' . substr(hash('sha256',$key),0,20);
          $aid = q_ins('attributes',['code'=>$code,'name'=>$name,'type'=>'text','filter'=>0,'sort'=>1000]);
          $known[$key] = $a = ['id'=>$aid,'type'=>'text'];
        }
        $num = null;
        if ($a['type']==='number') {
          $normalized = str_replace(',', '.', $value);
          if (!is_numeric($normalized)) continue;
          $num = (float)$normalized;
        }
        if (q('INSERT OR IGNORE INTO product_attrs (product_id,attribute_id,value_text,value_num) VALUES (?,?,?,?)',
          [$id,$a['id'],$num === null ? $value : null,$num])->rowCount()) $changes['attrs'] = 'attrs';
      }
      $gallery = q_all('SELECT ph.file,ph.ext,ph.orig_name,pp.sort FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=? ORDER BY pp.sort, ph.id',[$id]);
      $preferred = null;
      $seen = [];
      foreach ($gallery as $photo) {
        if ($photo['ext'] !== 'cdn') continue;
        [$provider, $key] = mp_photo_identity($photo['file']);
        $preferred ??= $provider;
        $seen[$provider][$key] = true;
      }
      $legacy = array_fill_keys(array_column(array_filter($gallery,fn($ph)=>$ph['ext'] !== 'cdn'),'orig_name'),true);
      $seedCover = $gallery && preg_match('~^oz-.*\.jpg$~i',$gallery[0]['orig_name'] ?? '');
      $sort = $gallery ? (int)end($gallery)['sort']+1 : 0;
      foreach ($urls as $url) {
        $file = basename(parse_url($url, PHP_URL_PATH));
        [$provider, $key] = mp_photo_identity($url);
        $preferred ??= $provider;
        if ($provider !== $preferred || isset($seen[$provider][$key]) || ($source === 'WB' && preg_match('~^\d+\.webp$~i',$file) && isset($legacy[$file]))) continue;
        $seen[$provider][$key] = true;
        $ph = q_ins('photos',['file'=>$url,'ext'=>'cdn','orig_name'=>$file,'created_at'=>now()]);
        $position = $seedCover ? (int)$gallery[0]['sort']-1 : $sort++;
        $seedCover = false;
        q_ins('product_photos',['product_id'=>$id,'photo_id'=>$ph,'sort'=>$position,'alt'=>'']);
        $changes['photos']='photos';
      }
      if ($changes) {
        q('UPDATE products SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('product',$id,product_snapshot($id),'publish','Фото и данные с маркетплейса');
      }
      $db->commit();
      return array_values($changes);
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

function mp_import_content() {
  $lock = fopen(cfg('data_dir') . '/mp-content.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy'];
  try {
    q('CREATE TABLE IF NOT EXISTS mp_excluded_skus (sku TEXT PRIMARY KEY COLLATE NOCASE)');
    $cfg = mp_api_settings(); $site=[];
    foreach (q_all('SELECT id,sku,description FROM products') as $p) {
      $k=norm_code($p['sku']);
      $site[$k] = array_key_exists($k,$site) ? null : $p;
    }
    $report=['catalog_import'=>1,'at'=>now(),'status'=>'done','sources'=>[],'errors'=>[]];
    $sources=[];
    if ($cfg['wb_token']) $sources['WB']=mp_wb_content($cfg['wb_token']);
    if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) $sources['Ozon']=mp_ozon_content($cfg,$site,$report['errors']);
    if (!$sources) $report['errors'][]='Заполните ключи в разделе «Маркетплейсы».';
    foreach ($sources as $source=>$cards) {
      $stats=['excluded'=>0,'created'=>0,'incomplete'=>0,'matched'=>0,'changed'=>0,'photos'=>0,'description'=>0,'attrs'=>0];
      try {
        foreach ($cards as [$sku,$desc,$attrs,$urls,$title,$category,$link,$brand]) {
          $sku = trim((string)$sku);
          $id = (int)q_val('SELECT id FROM products WHERE sku=?',[$sku]);
          if (!$id && q_val('SELECT 1 FROM mp_excluded_skus WHERE sku=?',[$sku])) continue;
          if ($id) $stats['matched']++;
          try {
            $changes=mp_fill_card($id,$sku,$title,$category,$source,$link,$desc,$attrs,$urls,$brand);
            if ($changes && !in_array($changes[0], ['incomplete','excluded'], true)) $stats['changed']++;
            foreach ($changes as $field) $stats[$field]++;
          } catch (Throwable $e) { $report['errors'][]=$source.' · '.$sku.': '.$e->getMessage(); }
        }
      } catch (Throwable $e) { $report['errors'][]=$source.': '.$e->getMessage(); }
      $report['sources'][$source]=$stats;
    }
    mp_refresh_prices($cfg,$report['errors']);
    setting_save('mp_content_last',$report);
    return $report;
  } finally { fclose($lock); }
}
