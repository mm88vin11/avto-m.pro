<?php
if (!defined('AVTOM')) exit;

// Account zero preserves legacy URLs, IDs, settings and the existing XML file.
function shop_id(string $kind): int {return (int)($GLOBALS['integration_shop'][$kind] ?? 0);}
function shop_list(string $kind): array {
  return [0=>'Основной'] + array_column(q_all('SELECT id,name FROM integration_shops WHERE kind=? ORDER BY id',[$kind]),'name','id');
}
function shop_select(string $kind,int $id): void {
  if (!isset(shop_list($kind)[$id])) throw new DomainException('Магазин не найден');
  $GLOBALS['integration_shop']=[$kind=>$id];
  avito_catalog_reset();
}
function shop_create(string $kind,string $name): int {
  $name=trim($name);
  if (!in_array($kind,['avito','mp'],true) || $name==='' || mb_strlen($name)>64) throw new DomainException('Укажите название магазина до 64 символов.');
  $pdo=db(); $pdo->beginTransaction();
  try {
    if (in_array(mb_strtolower($name),array_map('mb_strtolower',shop_list($kind)),true)) throw new DomainException('Такой магазин уже есть.');
    $id=q_ins('integration_shops',compact('name','kind'));
    if ($kind==='avito') {
      foreach (['avito_items','avito_log','avito_runs'] as $table) {
        $ddl=q_val("SELECT sql FROM sqlite_master WHERE type='table' AND name=?",[$table]);
        $pdo->exec(str_replace($table,$table.'_'.$id,$ddl));
      }
      db_catalog_change($pdo,"avito_items_$id","shop_{$id}_UPDATE");
      foreach (['INSERT','DELETE'] as $event) {
        $pdo->exec("CREATE TRIGGER shop_{$id}_{$event} AFTER $event ON avito_items_$id BEGIN UPDATE catalog_generation SET token=hex(randomblob(16)) WHERE id=1; END");
      }
      // Only taxonomy is shared at creation. No consent, keys, links or previous publication state.
      foreach (['avito_cats','avito_custom_leaves','avito_field_schemas','avito_parts_tree'] as $key)
        $pdo->prepare("INSERT INTO settings(key,value,updated_at) SELECT ?,value,updated_at FROM settings WHERE key=?")->execute(["shop.$id.$key",$key]);
    }
    $pdo->commit(); return $id;
  } catch(Throwable $e) { $pdo->rollBack(); throw $e; }
}
function shop_key(string $key): string {
  $av=shop_id('avito');
  if ($av && ($key==='avito'||str_starts_with($key,'avito_')) && $key!=='avito_product_codes') return "shop.$av.$key";
  $mp=shop_id('mp');
  if ($mp && (str_starts_with($key,'mp_ratings.') || str_starts_with($key,'mp_rating_status.'))) return "shop.$mp.$key";
  if ($mp && in_array($key,['mp_api','mp_api_last','mp_content_requested','mp_content_auto','mp_content_last','mp_prices_last_run','wb_sales_attempt','wb_discovered_shop'],true)) return "shop.$mp.$key";
  return $key;
}
function shop_sql(string $sql): string {
  $id=shop_id('avito');
  return $id ? preg_replace('~\bavito_(items|log|runs)\b~','$0_'.$id,$sql) : $sql;
}
function shop_av_path(string $file): string {
  return cfg('data_dir').'/'.(shop_id('avito')?'shop-'.shop_id('avito').'-':'').$file;
}
function shop_url(string $path): string {
  foreach (['avito'=>'/admin/avito','mp'=>'/admin/products/mp'] as $kind=>$route) {
    if (($id=shop_id($kind)) && str_starts_with($path,$route)) return '/admin/shop/'.$id.substr($path,6);
  }
  return $path;
}
// Explicit queue for all configured sources; preserve pending restore requests.
function shop_queue_all(): int {
  $count=0;
  $current=shop_id('mp');
  try {
    foreach (shop_list('mp') as $id=>$_) {
      shop_select('mp',$id);
      $cfg=mp_api_settings();
      if (!$cfg['wb_token'] && !($cfg['ozon_api_key'] && $cfg['ozon_client_id']) && !($cfg['ymarket_token'] && $cfg['ymarket_business_id'])) continue;
      $request=setting_raw('mp_content_requested');
      if (!empty($request['restore_deleted'])) continue;
      setting_save('mp_content_requested',['id'=>bin2hex(random_bytes(8)),'restore_deleted'=>false,'source'=>'']);
      $count++;
    }
  } finally { shop_select('mp',$current); }
  return $count;
}
function shop_run(string $kind,callable $fn): string {
  $result=[];
  try {
    foreach(shop_list($kind) as $id=>$name) {
      shop_select($kind,$id);
      try { $result[]=$name.' · '.$fn(); }
      catch(Throwable $e) { log_err("Shop $kind $id: ".$e->getMessage()); $result[]=$name.' · ошибка'; }
    }
  } finally { shop_select($kind,0); }
  return implode("\n",$result);
}
