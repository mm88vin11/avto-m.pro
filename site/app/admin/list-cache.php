<?php
if (!defined('AVTOM')) exit;

// Cache only list data. Permissions, forms, CSRF, exports and publishing stay request-specific.
function admin_list_cache(string $name, string $context, callable $build): array {
  if (db()->inTransaction()) return $build();
  $generation = static fn() => q_val('SELECT token FROM catalog_generation WHERE id=1');
  $file = cfg('data_dir').'/admin-'.$name.'.json';
  $prefix = APP_VERSION.'|'.date('Y-m-d').'|';
  $read = static function (string $key) use ($file): ?array {
    $handle = @fopen($file,'rb');
    if (!$handle) return null;
    try {
      if (fgets($handle,66)!==$key."\n") return null;
      $rows=json_decode(stream_get_contents($handle),true);
      return is_array($rows) ? $rows : null;
    } finally { fclose($handle); }
  };
  $hit=$read(hash('sha256',$prefix.$generation()));
  if ($hit!==null) return $hit;
  // Only one worker builds a cold list for each shop. Fast reads never wait.
  $lock=@fopen($file.'.lock','c');
  if ($lock && !flock($lock,LOCK_EX)) { fclose($lock); $lock=false; }
  try {
    $before=$generation();
    $key=hash('sha256',$prefix.$before);
    $hit=$read($key);
    if ($hit!==null) return $hit;
    $rows = $build();
    if ($before !== $generation()) return $rows;
    $data = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($data === false) return $rows;
    $tmp = @tempnam(cfg('data_dir'), 'list-');
    if ($tmp) {
      if (@file_put_contents($tmp, $key."\n".$data) === strlen($data)+65) @rename($tmp, $file);
      if (is_file($tmp)) @unlink($tmp);
    }
    return $rows;
  } finally {
    if ($lock) fclose($lock);
  }
}

function admin_avito_list(): array {
  @ini_set('memory_limit', '512M');
  $context = site_url();
  foreach (['autocatalog','brands','countries','leaves'] as $name) {
    $file = cfg('data_dir').'/avito-ref/'.$name.'.json';
    if (is_file($file)) $context .= $name.hash_file('sha256', $file);
  }
  // Allocate stable IDs before taking the generation of a newly imported batch.
  $missing = array_column(q_all('SELECT p.id FROM products p LEFT JOIN avito_items a ON a.product_id=p.id WHERE a.product_id IS NULL'), 'id');
  if ($missing) avito_items($missing);
  return admin_list_cache('avito'.(shop_id('avito')?:''), $context, static function () {
    $productKeys = array_flip(['id','sku','name','oem','category_id','published']);
    $itemKeys = array_flip(['in_feed','excluded','avito_url','title','price_fixed','discount','feed_at','test','avito_id']);
    $tags = $rows = [];
    $rules = avito_cat_rules();
    foreach (avito_catalog(null, false, true) as $id => $row) {
      $p = $row['p'];
      $slug = (string)($rules[(int)$p['category_id']]['leaf'] ?? '');
      $tags[$slug] ??= avito_schema_classification_tags(avito_schema_fields($slug)) + array_flip(['OEM','TNVED','OKPD2','Title']);
      $row['st'] = avito_status($row);
      $row['p'] = array_intersect_key($p, $productKeys) + ['photos'=>array_slice($p['photos'],0,1)];
      $row['ad'] = array_intersect_key($row['ad'], $tags[$slug]);
      $row['ad']['Title'] ??= avito_title($p,$row['item']);
      $row['default_title'] = trim((string)$row['item']['title']) === ''
        ? $row['ad']['Title'] : avito_title($p, ['title'=>null] + $row['item']);
      $row['item'] = array_intersect_key($row['item'], $itemKeys);
      $context = $row['document_context'];
      $row['doc_state'] = $context === '' ? '' : (avito_documents_confirmed($id,$context) ? 'ok' : substr($context,0,24));
      unset($row['document_context'], $row['document_tags']);
      $rows[$id] = $row;
    }
    return $rows;
  });
}
