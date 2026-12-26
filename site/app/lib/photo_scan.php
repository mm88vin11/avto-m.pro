<?php
if (!defined('AVTOM')) exit;

/** A batch can finish over several cron ticks. Recheck the source and
 * active gallery inside the publication transaction before exposing any URL. */
function gallery_wb_publish_ready(array $products,int $limit): int {
  $only=$products ? " AND json_extract(s.value,'$.id') IN (".implode(',',array_map('intval',$products)).')' : '';
  $ready=q_all("SELECT s.key,s.value FROM settings s WHERE s.key GLOB 'mp_wb_gallery.*' $only
    AND NOT EXISTS (SELECT 1 FROM json_each(s.value,'$.check') c LEFT JOIN photo_fingerprints f ON f.photo_id=c.value
      WHERE coalesce(f.signature,'')='') LIMIT ".(int)$limit);
  if ($ready) require_once __DIR__.'/mp_content.php';
  foreach ($ready as $row) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    mp_wb_gallery_finish($row['key'],$row['value']);
  }
  return count($ready);
}

function gallery_scan_pending(int $limit, array $products=[], int $seconds=30): array {
  if (!function_exists('curl_multi_init') || !function_exists('imagecreatefromstring')) return ['status'=>'unavailable'];
  $lock=fopen(cfg('data_dir').'/photo-fingerprints.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy'];
  try {
    $started=microtime(true);
    $limit=max(1,min(240,$limit));
    $onlyProducts=$products ? ' AND pp.product_id IN ('.implode(',',array_map('intval',$products)).')' : '';
    // Check replacements first, within the existing image and wall-clock limits.
    $pending=q_val("SELECT 1 FROM settings WHERE key GLOB 'mp_wb_gallery.*' LIMIT 1");
    $queue=[];
    if ($pending) {
      $only=$products ? " AND json_extract(s.value,'$.id') IN (".implode(',',array_map('intval',$products)).')' : '';
      $queue=q_all("SELECT ph.id,ph.file,ph.ext FROM settings s JOIN json_each(s.value,'$.check') c
        JOIN photos ph ON ph.id=c.value LEFT JOIN photo_fingerprints f ON f.photo_id=ph.id
        WHERE s.key GLOB 'mp_wb_gallery.*' $only AND (f.photo_id IS NULL OR (f.signature='' AND f.retry_at>0 AND f.retry_at<=?))
        ORDER BY s.updated_at,ph.id LIMIT $limit",[time()]);
    }
    $remaining=$limit-count($queue);
    if ($remaining>0) $queue=array_merge($queue,q_all("SELECT ph.id,ph.file,ph.ext FROM photos ph
      JOIN product_photos pp ON pp.photo_id=ph.id
      LEFT JOIN photo_fingerprints f ON f.photo_id=ph.id
      WHERE (f.photo_id IS NULL OR (f.signature='' AND f.retry_at>0 AND f.retry_at<=?))
      $onlyProducts
      GROUP BY ph.id ORDER BY MAX(pp.product_id) DESC, ph.id LIMIT $remaining",[time()]));
    $save=static function ($row,$signature,$retry): void {
      q('INSERT OR REPLACE INTO photo_fingerprints(photo_id,signature,retry_at)
        SELECT ?,?,? WHERE EXISTS (SELECT 1 FROM photos WHERE id=? AND file=? AND ext=?)',[$row['id'],$signature ?? '',$retry,$row['id'],$row['file'],$row['ext']]);
    };
    $counts=['processed'=>0,'ready'=>0,'retry'=>0];
    foreach (array_chunk($queue,isset($GLOBALS['avtom_budget']) ? 3 : 10) as $batch) {
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      if(microtime(true)-$started >= max(1,$seconds)) break;
      $multi=curl_multi_init();
      $handles=$bodies=[];
      foreach ($batch as $row) {
        $id=(int)$row['id'];
        $counts['processed']++;
        if ($row['ext']!=='cdn') {
          $signature=gallery_local_signature($row);
          $save($row,$signature,$signature ? 0 : time()+86400);
          if ($signature) $counts['ready']++; else $counts['retry']++;
          continue;
        }
        $cached=avito_photo_cache_path($row);
        if(is_file($cached)&&filesize($cached)>0&&filesize($cached)<6000000) {
          $signature=gallery_image_signature((string)file_get_contents($cached));
          if($signature){$save($row,$signature,0);$counts['ready']++;continue;}
        }
        if (!mp_photo_url_ok($row['file'])) { $save($row,null,0); continue; }
        $bodies[$id]='';
        $handle=curl_init($row['file']);
        curl_setopt_array($handle,[
          CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,
          CURLOPT_TIMEOUT=>7,CURLOPT_USERAGENT=>'Mozilla/5.0 AVTO-M Image Gallery',
          CURLOPT_WRITEFUNCTION=>static function ($ch,$data) use (&$bodies,$id) {
            if (strlen($bodies[$id])+strlen($data)>6000000) return 0;
            $bodies[$id].=$data;
            return strlen($data);
          },
        ]);
        curl_multi_add_handle($multi,$handle);
        $handles[$id]=[$row,$handle];
      }
      if ($handles) {
        do {
          $rc=curl_multi_exec($multi,$running);
          if ($running && $rc===CURLM_OK && curl_multi_select($multi,0.5)===-1) usleep(10000);
        } while ($running && $rc===CURLM_OK);
        foreach ($handles as $id=>[$row,$handle]) {
          $signature=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE)===200 && curl_errno($handle)===0 ? gallery_image_signature($bodies[$id]) : null;
          $save($row,$signature,$signature ? 0 : time()+86400);
          if ($signature) $counts['ready']++; else $counts['retry']++;
          curl_multi_remove_handle($multi,$handle);
        }
      }
    }
    if ($pending) $counts['wb_reviewed']=gallery_wb_publish_ready($products,$limit);
    if($counts['ready'] && function_exists('avito_touch')) avito_touch();
    return $counts;
  } finally { fclose($lock); }
}
