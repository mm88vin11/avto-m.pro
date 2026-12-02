<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__ . '/marketplace.php';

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
    yield [$c['vendorCode'] ?? '', $c['description'] ?? '', $attrs, $photos];
  }
}

function mp_ozon_content($cfg, $site, &$warnings) {
  $base = cfg('ozon_api') ?: 'https://api-seller.ozon.ru';
  $headers = ['Client-Id: ' . $cfg['ozon_client_id'], 'Api-Key: ' . $cfg['ozon_api_key']];
  $offers = array_filter(mp_ozon_offers($base, $headers), fn($sku) => !empty($site[norm_code($sku)]));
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
      yield [$sku, $description, $attrs, $photos];
    }
  }
}

function mp_download_photo($url) {
  $parts = parse_url($url);
  if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) ||
      !preg_match('~(?:^|\.)(?:wbbasket\.ru|wb\.ru|wbcontent\.net|ozone\.ru|ozonusercontent\.com)$~iD', $parts['host'] ?? ''))
    throw new RuntimeException('Неизвестный адрес CDN фотографии.');
  $tmp = tmpfile();
  if (!$tmp) throw new RuntimeException('Не удалось создать временный файл.');
  try {
    $ch = curl_init($url);
    $bytes = 0;
    curl_setopt_array($ch, [CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_WRITEFUNCTION => function ($ch, $block) use ($tmp, &$bytes) {
        $bytes += strlen($block); return $bytes > IMG_MAX_BYTES ? 0 : fwrite($tmp, $block);
      }]);
    if (!curl_exec($ch) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) throw new RuntimeException('Не удалось получить фото с CDN.');
    return image_import(stream_get_meta_data($tmp)['uri'], basename($parts['path']));
  } finally { fclose($tmp); }
}

function mp_fill_card($id, $description, $attrs, $urls, &$photoError) {
  if (draft_info('product', $id)) return [];
  $imported = []; $changes = [];
  try {
    if (!q_val('SELECT 1 FROM product_photos WHERE product_id=?', [$id])) {
      try {
        foreach (array_unique(array_filter($urls, fn($u) => is_string($u) && $u !== '')) as $u) $imported[] = mp_download_photo($u);
      } catch (Throwable $e) {
        $photoError = $e->getMessage();
      }
    }
    $db = db();
    $db->beginTransaction();
    try {
      if (draft_info('product', $id)) { $db->rollBack(); return []; }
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
      if ($imported && !$photoError && !q_val('SELECT 1 FROM product_photos WHERE product_id=?',[$id])) {
        foreach ($imported as $sort=>$ph) q_ins('product_photos',['product_id'=>$id,'photo_id'=>$ph,'sort'=>$sort,'alt'=>'']);
        $changes[]='photos';
      }
      if ($changes) {
        q('UPDATE products SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('product',$id,product_snapshot($id),'publish','Фото и данные с маркетплейса');
      }
      $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    if (in_array('photos',$changes,true)) $imported=[];
    return array_values($changes);
  } finally { foreach ($imported as $ph) photo_delete_if_orphan($ph); }
}

function mp_import_content() {
  $lock = fopen(cfg('data_dir') . '/mp-content.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy'];
  try {
    $cfg = mp_api_settings(); $site=[];
    foreach (q_all('SELECT id,sku,description FROM products') as $p) {
      $k=norm_code($p['sku']);
      $site[$k] = array_key_exists($k,$site) ? null : $p;
    }
    $report=['at'=>now(),'status'=>'done','sources'=>[],'errors'=>[]];
    $sources=[];
    if ($cfg['wb_token']) $sources['WB']=mp_wb_content($cfg['wb_token']);
    if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) $sources['Ozon']=mp_ozon_content($cfg,$site,$report['errors']);
    if (!$sources) $report['errors'][]='Заполните ключи в разделе «Маркетплейсы».';
    foreach ($sources as $source=>$cards) {
      $stats=['matched'=>0,'changed'=>0,'photos'=>0,'description'=>0,'attrs'=>0];
      try {
        foreach ($cards as [$sku,$desc,$attrs,$urls]) {
          $p=$site[norm_code($sku)] ?? null;
          if (!$p) continue;
          $stats['matched']++;
          try {
            $photoError = null;
            $changes=mp_fill_card($p['id'],$desc,$attrs,$urls,$photoError);
            if ($photoError) $report['errors'][]=$source.' · '.$sku.': '.$photoError;
            if ($changes) $stats['changed']++;
            foreach ($changes as $field) $stats[$field]++;
          } catch (Throwable $e) { $report['errors'][]=$source.' · '.$sku.': '.$e->getMessage(); }
        }
      } catch (Throwable $e) { $report['errors'][]=$source.': '.$e->getMessage(); }
      $report['sources'][$source]=$stats;
    }
    setting_save('mp_content_last',$report);
    return $report;
  } finally { fclose($lock); }
}
