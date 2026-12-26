<?php
if (!defined('AVTOM')) exit;

// Account zero preserves legacy URLs, IDs, settings and the existing XML file.
function shop_id(string $kind): int {return (int)($GLOBALS['integration_shop'][$kind] ?? 0);}
function shop_list(string $kind): array {
  if (!in_array($kind,['mp','avito'],true)) throw new DomainException('Неизвестная группа магазинов.');
  return [0=>'Основной'] + array_column(q_all('SELECT id,name FROM integration_shops WHERE kind=? ORDER BY id',[$kind]),'name','id');
}
function shop_select(string $kind,int $id): void {
  if (!isset(shop_list($kind)[$id])) throw new DomainException('Магазин не найден');
  $GLOBALS['integration_shop']=[$kind=>$id];
  avito_catalog_reset();
}

/** Ключи всегда постоянные: 0 — основной кабинет, manual — нет активной привязки по API. */
function shop_source_options(): array {
  return shop_list('mp') + ['manual'=>'Без привязки к магазину'];
}

/** null сохраняет прежний отбор всего каталога, включая будущие магазины. */
function shop_source_selection(array $settings): ?array {
  $selected=$settings['source_shops'] ?? null;
  if ($selected===null) return null;
  if (!is_array($selected) || !$selected || !array_is_list($selected)) {
    throw new DomainException('Не удалось прочитать список магазинов для Авито. Проверьте настройки выгрузки.');
  }
  return $selected;
}

/** Проверяет полученные от владельца значения и сохраняет порядок независимо от порядка кликов. */
function shop_source_input(array $in,array $settings): ?array {
  $before=shop_source_selection($settings);
  $mode=$in['source_mode'] ?? null;
  if ($mode===null) return $before; // Неполная или старая форма не должна расширять выгрузку.
  if (!in_array($mode,['all','selected'],true)) throw new DomainException('Выберите источники товаров для Авито.');
  $selected=null;
  if ($mode==='selected') {
    $requested=$in['source_shops'] ?? [];
    if (!is_array($requested) || !$requested) throw new DomainException('Выберите хотя бы один источник товаров для Авито.');
    $options=shop_source_options();
    $keys=[];
    foreach ($requested as $id) {
      if ((!is_int($id) && !is_string($id)) || !isset($options[$id])) {
        throw new DomainException('Такого магазина нет. Обновите страницу и повторите выбор.');
      }
      $keys[$id]=true;
    }
    $selected=array_keys(array_intersect_key($options,$keys));
  }
  if ($before!==$selected && !in_array($in['confirm_source_change'] ?? null,['1',1],true)) {
    throw new DomainException('Подтвердите смену источников. Авито может добавить новые объявления и снять прежние.');
  }
  return $selected;
}

/** У карточки может быть несколько площадок. Совпадения хотя бы одной достаточно, XML ID остаётся общим. */
function shop_source_matches(array $product,array $settings): bool {
  $selected=shop_source_selection($settings);
  if ($selected===null) return true;
  if (empty($product['market_ids'])) return in_array('manual',$selected,true);
  foreach ($product['market_ids'] as $market=>$_) {
    if (in_array($product['market_shops'][$market] ?? 0,$selected,true)) return true;
  }
  return false;
}

/** A complete source listing may be shorter after changing seller credentials.
 * Keep previous links and listings, but do not auto-add from a stale link alone. */
function shop_sources_missing(array $product, array $settings): bool {
  $selected=shop_source_selection($settings);
  $missing=false;
  foreach ($product['market_ids'] ?? [] as $market=>$id) {
    $shop=(int)($product['market_shops'][$market] ?? 0);
    if ($selected!==null && !in_array($shop,$selected,true)) continue;
    if (!isset(setting_global("mp_missing_ids.$shop.$market")[$id])) return false;
    $missing=true;
  }
  return $missing;
}

/** Check reports without switching the current Avito shop or clearing its XML cache.
 * The scheduler checks all shops. HTTP readers can also run independently of cron. */
function market_sources_ready(?array $selected=null): bool {
  foreach (shop_list('mp') as $shop=>$_) {
    if ($selected!==null && !in_array($shop,$selected,true)) continue;
    $prefix=$shop ? "shop.$shop." : '';
    if (setting_global($prefix.'mp_content_requested')) return false;
    $last=setting_global($prefix.'mp_content_last') ?: [];
    foreach ([$last,$last['full_run'] ?? [],$last['wb_delta'] ?? []] as $report) {
      if (!empty($report['conflicts']) || !empty($report['errors']) ||
          in_array($report['status']??'', ['partial','busy','error'], true)) return false;
    }
    $prices=setting_global($prefix.'mp_prices_last_run');
    if (!empty($prices['errors']) && ($prices['at']??0) >= strtotime($last['at']??'')) return false;
  }
  return true;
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
    if (!($id=shop_id($kind)) || !str_starts_with($path,$route)) continue;
    if ($path===$route || str_contains('/?#',$path[strlen($route)])) return '/admin/shop/'.$id.substr($path,6);
  }
  return $path;
}
/** Список проверен один раз. Вложенный обход не должен менять кабинет вызывающего кода. */
function shop_each(string $kind,callable $visit): void {
  $current=$GLOBALS['integration_shop'] ?? [];
  try {
    foreach (shop_list($kind) as $id=>$name) {
      $GLOBALS['integration_shop']=[$kind=>$id];
      avito_catalog_reset();
      $visit($id,$name);
    }
  } finally {
    $GLOBALS['integration_shop']=$current;
    avito_catalog_reset();
  }
}

/** Один полный импорт на магазин. Проверяем запрос восстановления в момент записи, в том числе при одновременной отправке форм. */
function shop_queue_all(): int {
  $count=0;
  shop_each('mp',static function () use (&$count) {
    $cfg=mp_api_settings();
    if (!$cfg['wb_token'] && !($cfg['ozon_api_key'] && $cfg['ozon_client_id']) && !($cfg['ymarket_token'] && $cfg['ymarket_business_id'])) return;
    $key=shop_key('mp_content_requested');
    $request=['id'=>bin2hex(random_bytes(8)),'restore_deleted'=>false,'source'=>''];
    q("INSERT INTO settings(key,value,updated_at) VALUES(?,?,?)
      ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at
      WHERE COALESCE(json_extract(settings.value,'$.restore_deleted'),0)=0
        AND (json_extract(settings.value,'$.id') IS NULL OR json_extract(settings.value,'$.source')='ymarket')",
      [$key,json_encode($request),now()]);
    unset($GLOBALS['avtom_settings_cache'][$key]);
    $pending=setting_raw('mp_content_requested');
    if ($pending && empty($pending['restore_deleted']) && empty($pending['source'])) $count++;
  });
  return $count;
}
function shop_run(string $kind,callable $fn): string {
  $result=[];
  shop_each($kind,static function ($id,$name) use ($kind,$fn,&$result) {
    try { $result[]=$name.' · '.$fn(); }
    catch(Throwable $e) { log_err("Shop $kind $id: ".$e->getMessage()); $result[]=$name.' · ошибка'; }
  });
  return implode("\n",$result);
}

/** Product code decisions are shared. Either invalidate every affected feed or roll back the whole edit. */
function shop_save_avito_codes(array $saved,string $generation): void {
  $db=db();
  $db->beginTransaction();
  try {
    if ($generation==='' || q_val('SELECT token FROM catalog_generation WHERE id=1')!==$generation)
      throw new DomainException('Каталог изменился во время сохранения кодов. Обновите страницу и сверьте данные.');
    setting_save('avito_product_codes',$saved);
    $stamp=microtime(true);
    shop_each('avito',static function () use ($stamp):void {
      setting_save('avito_feed_dirty',$stamp);
    });
    $db->commit();
  } catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    avito_catalog_reset();
    throw $error;
  }
}
