<?php
if (!defined('AVTOM') || PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/** Avoid calling the upload or profile API for a disabled, manual or unconfigured shop. */
function market_avito_task(): string {
  $s=setting_raw('avito');
  if (cfg('avito_hold',false) || empty($s['enabled']) || empty($s['auto_trigger']) || ($s['mode']??'')!=='all'
      || !setting_raw('avito_profile') || avito_profile_manual() || !avito_configured()) return '';
  $last=strtotime(setting_raw('avito_cron_last')['finished']??'') ?: 0;
  if ($last <= time()-3600 || (avito_status_review_needed() && $last<=time()-900)) return 'cron';
  // A protected shop may still need status and schema reads, but never a dispatch.
  if (!empty(setting_raw('avito_online')['hold']) || !empty(setting_raw('avito_cron_last')['errors'])) return '';
  if (avito_upload_wait() || time()-(int)setting_raw('avito_auto_checked')<900) return '';
  $meta=setting_raw('avito_feed') ?: [];
  if ((float)setting_raw('avito_feed_dirty') > (float)($meta['built_dirty']??-1)
      || (!empty($meta['count']) && avito_auto_upload_due($s,$meta))) return 'dispatch';
  return '';
}

/** null means no safe attribution. shop_run emits one line per shop in ID order.
 * Match the whole expected prefix, including punctuation in user-entered names.
 * A partial result must also be present in that exact shop's persisted report. */
function market_queue_partial_shops(string $result): ?array {
  if (q_val("SELECT 1 FROM settings WHERE (key GLOB '*mp_content_last' OR key GLOB '*mp_prices_last_run'
      OR key GLOB '*mp_content_requested') AND NOT json_valid(value) LIMIT 1")) return null;
  $shops=shop_list('mp');
  $lines=explode("\n",$result);
  if (count($lines)!==count($shops)) return null;
  $partial=[];
  $index=0;
  foreach ($shops as $id=>$name) {
    $prefix=$name.' · ';
    $line=$lines[$index++];
    if (!str_starts_with($line,$prefix)) return null;
    $state=substr($line,strlen($prefix));
    if (!in_array($state,['','done','partial','prices','WB · done','WB · partial'],true)) return null;
    $key=$id?"shop.$id.":'';
    // mp_run_shops deletes fulfilled requests via conditional SQL, bypassing the request cache.
    foreach (['mp_content_last','mp_content_requested','mp_prices_last_run'] as $field)
      unset($GLOBALS['avtom_settings_cache'][$key.$field]);
    if (setting_global($key.'mp_content_requested')) return null;
    $prices=setting_global($key.'mp_prices_last_run')??[];
    if (!is_array($prices) || (isset($prices['status']) && $prices['status']!=='done')) return null;
    $last=setting_global($key.'mp_content_last')??[];
    if (!is_array($last)) return null;
    $delta=$last['wb_delta']??[];
    $known=false;
    foreach ([$last,$last['full_run']??[],$delta] as $report) {
      if ($report===[]) continue;
      if (!is_array($report) || !in_array($report['status']??null,['done','partial'],true)) return null;
      if ($report['status']==='partial') $known=true;
    }
    if (in_array($state,['done','partial','WB · done','WB · partial'],true)) {
      $wb=str_starts_with($state,'WB · ');
      if ((($wb?$delta:$last)['status']??null)!==($wb?substr($state,strlen('WB · ')):$state)) return null;
    }
    if ($known) $partial[]=$id;
    elseif (!market_sources_ready([$id])) return null;
  }
  return $partial;
}

/** During a partial import only independent, explicitly selected profiles may run.
 * Protect prior placements and shared cards, including unbound legacy price URLs. */
function market_queue_route_ready(array $partial,array $settings): bool {
  if (!$partial) return true;
  $selected=shop_source_selection($settings);
  if (!$selected || array_intersect($partial,$selected)) return false;
  $shops=shop_list('mp');
  foreach ($selected as $id) if (!is_int($id) || !isset($shops[$id])) return false;
  if (!market_sources_ready($selected)) return false;
  $ids=implode(',',$selected);
  $affected=implode(',',array_map('intval',$partial));
  if (q_val("SELECT 1 FROM avito_items a WHERE (a.in_feed=1 OR a.avito_status='active')
      AND NOT EXISTS (SELECT 1 FROM mp_product_ids i WHERE i.product_id=a.product_id
        AND i.retired=0 AND i.shop_id IN ($ids)) LIMIT 1")) return false;
  if (q_val("SELECT 1 FROM mp_product_ids i JOIN products p ON p.id=i.product_id
      WHERE i.retired=0 AND i.shop_id IN ($ids) AND (
        EXISTS (SELECT 1 FROM mp_product_ids x WHERE x.product_id=i.product_id AND x.shop_id IN ($affected))
        OR EXISTS (SELECT 1 FROM product_links l JOIN marketplaces m ON m.id=l.mp_id
          WHERE l.product_id=i.product_id AND m.code IN ('wb','ozon','ymarket')
          AND NOT EXISTS (SELECT 1 FROM mp_product_ids x WHERE x.product_id=i.product_id AND x.market=m.code AND x.retired=0))
        OR (coalesce(p.wb_url,'')<>'' AND NOT EXISTS (SELECT 1 FROM mp_product_ids x WHERE x.product_id=i.product_id AND x.market='wb' AND x.retired=0))
        OR (coalesce(p.ozon_url,'')<>'' AND NOT EXISTS (SELECT 1 FROM mp_product_ids x WHERE x.product_id=i.product_id AND x.market='ozon' AND x.retired=0))
      ) LIMIT 1")) return false;
  if (in_array(0,$partial,true)) {
    // Unbound Ozon and legacy Market prices may fall back to the main seller's SKU.
    $snap=setting_global('mp_display_prices')?:[];
    if (!empty($snap['ozon']['items']) || !empty($snap['ymarket']['legacy_items'])
        || (empty($snap['ymarket']['scope']) && !empty($snap['ymarket']['items']))) return false;
  }
  return true;
}

function market_sync_queue(bool $publish): int {
  $result=mp_run_shops();
  if (trim($result)!=='') echo $result,"\n";
  $partial=market_queue_partial_shops($result);
  if ($partial===null) {
    fwrite(STDERR, "Проверьте отчёт импорта. Автоматическая отправка приостановлена.\n");
    return 2;
  }
  $failed=(bool)$partial;
  if ($failed) fwrite(STDERR,"Неполный импорт в магазинах № ".implode(', ',$partial).". Проверьте отчёты.\n");
  else {
    $scan=gallery_scan_pending(24,[],12);
    if (!empty($scan['processed'])) echo 'photos ',(int)$scan['processed'],"\n";
  }
  if (!$publish) return $failed ? 2 : 0;
  shop_each('avito',static function ($id) use (&$failed,$partial) {
    try {
      $task=market_avito_task();
      if (!$task) return;
      if (!market_queue_route_ready($partial,setting_raw('avito')?:[])) {
        fwrite(STDERR,"Авито #$id — отправка приостановлена из-за неполной сверки источников.\n");
        $failed=true;
        return;
      }
      if ($task==='cron') {
        $state=avito_cron();
        if (!empty(setting_raw('avito_cron_last')['errors'])) $failed=true;
      } else {
        $state=avito_dispatch();
      }
      echo 'avito #',$id,' ',$state,"\n";
    } catch (Throwable $error) {
      $failed=true;
      avito_log('Плановый запуск. '.avito_human_error($error),'error');
      fwrite(STDERR,"Авито #$id — проверьте журнал.\n");
    }
  });
  return $failed ? 2 : 0;
}
