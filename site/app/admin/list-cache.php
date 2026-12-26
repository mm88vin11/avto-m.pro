<?php
if (!defined('AVTOM')) exit;

// Cache only list data. Permissions, forms, CSRF, exports and publishing stay request-specific.
function admin_list_cache(string $name, string $context, callable $build, ?callable $onMiss=null, ?int &$deadline=null): array {
  if (defined('AVTOM_AUDIT_DB') || db()->inTransaction()) return $build();
  $tokenId = in_array($name,['attention','product-search'],true) ? 2 : 1;
  $generation = static fn() => q_val('SELECT token FROM catalog_generation WHERE id=?',[$tokenId]);
  $file = cfg('data_dir').'/admin-'.$name.'.json';
  $prefix = APP_VERSION.'|'.date('Y-m-d').'|'.$context.'|';
  $read = static function (string $key) use ($file): ?array {
    $handle = @fopen($file,'rb');
    if (!$handle) return null;
    try {
      // A certificate may expire before the next calendar day or database change.
      $header=explode(' ',trim((string)fgets($handle,96)));
      if (count($header)!==2 || $header[0]!==$key || !ctype_digit($header[1]) || (int)$header[1]<=time()) return null;
      $rows=json_decode(stream_get_contents($handle),true);
      return is_array($rows) ? $rows : null;
    } finally { fclose($handle); }
  };
  $hit=$read(hash('sha256',$prefix.$generation()));
  if ($hit!==null) return $hit;
  if ($onMiss) $onMiss();
  // Web requests share a cold build. A throttled CLI job may sleep for minutes
  // between batches and must never keep an interactive request waiting.
  $lock=(PHP_SAPI==='cli' && isset($GLOBALS['avtom_budget'])) ? false : @fopen($file.'.lock','c');
  if ($lock && !flock($lock,LOCK_EX)) { fclose($lock); $lock=false; }
  try {
    $before=$generation();
    $key=hash('sha256',$prefix.$before);
    $hit=$read($key);
    if ($hit!==null) return $hit;
    $rows = $build();
    if ($before !== $generation()) return $rows;
    if ($deadline===null && str_starts_with($name,'avito')) {
      foreach ($rows as $row) if (isset($row['documents_until'])) $deadline=min($deadline ?? PHP_INT_MAX, $row['documents_until']);
    }
    $header=$key.' '.($deadline ?? PHP_INT_MAX)."\n";
    $data = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($data === false) return $rows;
    $tmp = @tempnam(cfg('data_dir'), 'list-');
    if ($tmp) {
      if (@file_put_contents($tmp, $header.$data) === strlen($header)+strlen($data) && $before === $generation()) @rename($tmp, $file);
      if (is_file($tmp)) @unlink($tmp);
    }
    return $rows;
  } finally {
    if ($lock) fclose($lock);
  }
}

function admin_avito_list_context(): string {
  @ini_set('memory_limit', '512M');
  $context = site_url();
  foreach (['autocatalog','brands','countries','leaves'] as $name) {
    $file = cfg('data_dir').'/avito-ref/'.$name.'.json';
    if (is_file($file)) $context .= $name.hash_file('sha256', $file);
  }
  // Allocate stable IDs before taking the generation of a newly imported batch.
  $missing = array_column(q_all('SELECT p.id FROM products p LEFT JOIN avito_items a ON a.product_id=p.id WHERE a.product_id IS NULL'), 'id');
  if ($missing) avito_items($missing);
  return $context;
}

function admin_avito_list(bool $audit = false, ?string $context = null): array {
  $context ??= admin_avito_list_context();
  // Подробные причины нужны только для проверки каталога. Обычный список остаётся компактным.
  $cache = ($audit ? 'avito-audit' : 'avito').(shop_id('avito')?:'');
  return admin_list_cache($cache, $context, static function () use ($audit) {
    $productKeys = array_flip(['id','sku','name','oem','category_id','brand_id','published']);
    $itemKeys = array_flip(['in_feed','excluded','avito_url','title','price_fixed','discount','feed_at','removed_at','test','avito_id','avito_status']);
    if ($audit) {
      $productKeys += array_flip(['market_ids', 'market_shops']);
      $itemKeys = array_flip(['ad_id','in_feed','avito_id','avito_status','status_at']);
    }
    $tags = $rows = [];
    $rules = avito_cat_rules();
    foreach (avito_catalog(viewCache:true, viewProduct:0) as $id => $row) {
      $p = $row['p'];
      $slug = (string)($rules[(int)$p['category_id']]['leaf'] ?? '');
      if (!isset($tags[$slug])) {
        $schema=avito_schema_fields($slug);
        $tags[$slug] = avito_schema_classification_tags($schema)
          + array_flip(array_filter(avito_schema_number_tags($schema)))
          + array_flip(['OEM','Originality','TNVED','OKPD2','Title']);
      }
      $row['st'] = avito_status($row);
      if (!$audit) $row['planned']=!empty($row['in_feed']) || avito_oem_guard_count([$row])>0;
      if ($audit) {
        $row['_diagnostic_issues'] = avito_diagnostic_issues($row);
        $row['_source_skus'] = array_column($p['_mp_sources'] ?? [], 'offer_code');
      }
      $row['p'] = array_intersect_key($p, $productKeys);
      $row['ad'] = array_intersect_key($row['ad'], $tags[$slug]);
      $row['item'] = array_intersect_key($row['item'], $itemKeys) + ['edit_until'=>avito_edit_limit($row['item'])];
      if ($audit) {
        $row['st'] = ['k'=>$row['st']['k'], 'label'=>$row['st']['label']];
        unset($row['document_context'], $row['document_tags'], $row['base_reason']);
        $rows[$id] = $row;
        continue;
      }
      $row['p']['photos'] = array_slice($p['photos'],0,1);
      $row['ad']['Title'] ??= avito_title($p,$row['item']);
      $row['default_title'] = trim((string)$row['item']['title']) === ''
        ? $row['ad']['Title'] : avito_title($p, ['title'=>null] + $row['item']);
      $context = $row['document_context'];
      $row['doc_state'] = $context === '' ? '' : (avito_documents_confirmed($id,$context) ? 'ok' : substr($context,0,24));
      unset($row['document_context'], $row['document_tags']);
      $rows[$id] = $row;
    }
    return $rows;
  });
}

/** На входе достаточно первой страницы и индекса выбора для массовых действий.
 * Фильтры загружают полные данные по запросу. В кэше нет разметки, прав и CSRF. */
function admin_avito_page(array $f, int $requestedPage, ?callable $onMiss=null): array {
  $context = admin_avito_list_context();
  $deadline = null;
  $build = static function () use ($context,$f,$requestedPage,&$deadline): array {
    $cat = admin_avito_list(false, $context);
    $has = [];
    $counts = ['ready' => 0, 'feed' => 0, 'former'=>0, 'unknown'=>0, 'archived'=>0, 'removed'=>0, 'active' => 0, 'review' => 0, 'wait' => 0, 'rejected' => 0, 'hidden' => 0, 'off' => 0, 'problem' => 0, 'schema' => 0, 'fitment'=>0, 'codeconflict'=>0];
    $rows = [];
    $brandCounts=[];
    $history = $f['history'] ?? '';
    $multiple=$f['multiple']??'';
    $snapshot=$multiple!==''?avito_multiple_snapshot():[];
    $qn = norm_code($f['q']); $ql = mb_strtolower($f['q']);
    foreach ($cat as $id => $row) {
      if (isset($row['documents_until'])) $deadline=min($deadline ?? PHP_INT_MAX, $row['documents_until']);
      $st = $row['st'];
      $row['ready_all'] = empty($row['item']['excluded']) && $row['base_reason']===''; // попадёт в файл в режиме «Весь каталог»
      $row['broken'] = $row['ready_all'] && $row['problems'];
      // The general XML uses the whole account, even when the user filters the list.
      if ($row['planned']) $has['planned']=true;
      if ($row['p']['published']) $has['published'] = true;
      if ($row['broken']) $has[!empty($row['schema_missing']) ? 'schema' : 'problem'] = true;
      if ($row['ready_all'] && !$row['problems']) $has['ready'] = true;
      $has[$st['k']] = true;
      if ($ql !== '') {
        $codes = norm_code($row['p']['sku'] . ' ' . $row['p']['oem'] . ' ' . implode(' ', $row['oem_info']['candidates'] ?? []));
        if (!str_contains(mb_strtolower($row['p']['name']), $ql) && ($qn === '' || !str_contains($codes, $qn))) continue;
      }
      if ($f['cat'] && (int)$row['p']['category_id'] !== $f['cat']) continue;
      if (!avito_matches_history($row['item'], $history)) continue;
      if ($multiple!=='' && !avito_multiple_matches($multiple,$row['item'],$snapshot)) continue;
      $issues=$row['broken'] && empty($row['schema_missing']) ? implode(' ', $row['problems']) : '';
      $fitment=str_contains($issues,'Авто для') || str_contains($issues,'CompatibleCars');
      $codeConflict=str_contains($issues,'Разные значения «');
      $ok = match ($f['st']) {
        '' => (int)$row['p']['published'] || (int)$row['item']['avito_id'],
        'active','archived','removed' => $row['item']['avito_status']===$f['st'],
        'feed' => $row['planned'], 'former'=>!empty($row['item']['in_feed']), 'test' => (int)$row['item']['test'], 'excluded' => (int)$row['item']['excluded'],
        'nowb' => $row['price']['wb'] === null && (int)$row['p']['published'],
        'own' => $row['item']['discount'] !== null || $row['item']['price_fixed'] !== null,
        'fitment' => $fitment, 'codeconflict' => $codeConflict,
        'problem' => $row['broken'] && empty($row['schema_missing']),
        'schema' => $row['broken'] && !empty($row['schema_missing']),
        'ready' => $row['ready_all'] && !$row['problems'],
        'review' => in_array($st['k'], ['review', 'wait'], true),
        default => $st['k'] === $f['st'],
      };
      $brand=avito_brand_id($row['p']);
      if ($ok) $brandCounts[$brand]=($brandCounts[$brand]??0)+1;
      if (!avito_brand_matches($row['p'],$f['brand']??0)) continue;
      if ($row['planned']) $counts['feed']++;
      if (in_array($row['item']['avito_status'],['archived','removed'],true)) $counts[$row['item']['avito_status']]++;
      if (!empty($row['item']['in_feed'])) $counts['former']++;
      if ($st['k']!=='active' && $row['item']['avito_status']==='active') $counts['active']++;
      if (isset($counts[$st['k']]) && !in_array($st['k'],['problem','ready','schema'],true)) $counts[$st['k']]++;
      if ($fitment) $counts['fitment']++;
      if ($codeConflict) $counts['codeconflict']++;
      if ($row['broken']) $counts[!empty($row['schema_missing']) ? 'schema' : 'problem']++;
      if ($row['ready_all'] && !$row['problems']) $counts['ready']++;
      if ($ok) $rows[$id] = $row;
    }
    $sortFn = match ($f['sort']) {
      'price_desc' => fn($a, $b) => ($b['price']['price'] ?? -1) <=> ($a['price']['price'] ?? -1),
      'price_asc' => fn($a, $b) => ($a['price']['price'] ?? PHP_INT_MAX) <=> ($b['price']['price'] ?? PHP_INT_MAX),
      'updated' => fn($a, $b) => strcmp((string)$b['item']['feed_at'], (string)$a['item']['feed_at']),
      'name' => fn($a, $b) => strcmp(mb_strtolower($a['p']['name']), mb_strtolower($b['p']['name'])),
      default => null,
    };
    if ($sortFn) uasort($rows, $sortFn);
    $total = count($rows);
    $per = 24;
    $pages = max(1, (int)ceil($total / $per));
    $page = min($pages, $requestedPage);
    $pageRows = array_slice($rows, ($page - 1) * $per, $per, true);
    $index = array_map(static fn($r) => [
      $r['p']['sku'], $r['doc_state'], !$r['problems'] && $r['ready_all'], $r['item']['avito_status']==='active', (int)($r['item']['avito_id']??0)
    ], $rows);
    return [$has, $counts, $total, $pages, $page, $pageRows, $index, $brandCounts];
  };
  if ($requestedPage !== 1 || $f['q'] !== '' || $f['st'] !== '' || $f['cat'] !== 0 || !empty($f['brand']) || ($f['history'] ?? '') !== '' || ($f['multiple'] ?? '') !== '' || $f['sort'] !== '') return $build();
  return admin_list_cache('avito-first-quantity'.(shop_id('avito')?:''), $context, $build, $onMiss, $deadline);
}
