<?php
/** Owner-initiated changes only. No feed, scheduler or catalog write uses this API. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

function avito_stock_input(array $post): array {
  $single = isset($post['product_id']);
  if ($single) {
    $id = filter_var($post['product_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id || !is_string($post['quantity'] ?? null)) throw new DomainException('Откройте карточку товара заново.');
    $rows = [[$id, trim($post['quantity'])]];
  } else {
    $text = $post['stock_rows'] ?? null;
    if (!is_string($text) || strlen($text) > 8192) throw new DomainException('Вставьте до 10 строк из таблицы.');
    $rows = [];
    foreach (preg_split('~\R~u', $text) ?: [] as $line) {
      if (trim($line) === '') continue;
      $parts = array_map('trim', preg_split('~[;\t]~', $line));
      if ($parts[0] === '' || count($parts)>2) throw new DomainException('В каждой строке нужен артикул и, для изменения остатка, количество.');
      $rows[] = [$parts[0], $parts[1] ?? ''];
    }
  }
  if (!$rows || count($rows)>10) throw new DomainException('Укажите от 1 до 10 товаров за раз.');
  $items = [];
  foreach ($rows as [$key,$quantity]) {
    if ($quantity !== '' && !preg_match('~^[1-9][0-9]{0,5}$~D',$quantity)) throw new DomainException('Количество должно быть целым числом от 1 до 999999.');
    $candidates = q_all('SELECT id,sku FROM products WHERE '.($single ? 'id=?' : 'sku=? COLLATE BINARY').' LIMIT 2',[$key]);
    if (count($candidates)!==1) throw new DomainException('Артикул «'.$key.'» не найден или неоднозначен. Проверьте его в товарах.');
    $id = (int)$candidates[0]['id'];
    if (isset($items[$id])) throw new DomainException('Товар указан дважды. Оставьте одну строку на каждый артикул.');
    $items[$id] = ['sku'=>$candidates[0]['sku'],'quantity'=>$quantity==='' ? null : (int)$quantity];
  }
  return $items;
}

function avito_stock_bindings(array $items): array {
  $ids = array_keys($items);
  $catalog = products_all(false,true,$ids,false);
  $ads = array_column(q_all('SELECT product_id,avito_id,avito_status,excluded FROM avito_items WHERE product_id IN ('.
    implode(',',array_fill(0,count($ids),'?')).')',$ids), null,'product_id');
  $settings = avito_settings();
  $bound = [];
  foreach ($items as $id=>$item) {
    $p = $catalog[$id] ?? null;
    $ad = $ads[$id] ?? [];
    $remote = filter_var($ad['avito_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$p || $p['sku']!==$item['sku'] || !shop_source_matches($p,$settings)
      || !$remote || $ad['avito_status']!=='active' || !empty($ad['excluded'])) {
      throw new DomainException('Проверьте товар «'.$item['sku'].'» и обновите статусы. Нужна активная привязка в выбранном кабинете.');
    }
    if (isset($bound[$remote])) throw new DomainException('Одно объявление привязано к нескольким товарам.');
    if ($item['quantity']!==null && ($p['stock']!=='in' || $settings['availability']==='Под заказ')) {
      throw new DomainException('Наличие товара «'.$p['sku'].'» не подтверждено. Проверьте карточку товара и настройки Авито.');
    }
    if (isset($p['stock_text']) && is_numeric($p['stock_text']) && $item['quantity']>(int)$p['stock_text']) {
      throw new DomainException('Количество «'.$p['sku'].'» больше указанного в разделе «Товары». Проверьте остаток.');
    }
    $bound[$remote] = $item + ['product_id'=>$id,'site_stock'=>$p['stock_text'] ?? null];
  }
  return $bound;
}

/** The stock response is sparse. Missing rows do not mean zero, one or unlimited. */
function avito_stock_read(array $ads, callable $api): array {
  $response = $api('POST','/stock-management/1/info',['json'=>['item_ids'=>array_keys($ads),'strong_consistency'=>true]]);
  $result = [];
  foreach ($response['stocks'] ?? [] as $r) {
    $id = $r['item_id'] ?? null;
    if (!is_int($id) || !isset($ads[$id]) || isset($result[$id]) || !is_int($r['quantity'] ?? null)
      || !is_bool($r['is_unlimited'] ?? null) || !is_bool($r['is_multiple'] ?? null) || !is_bool($r['is_out_of_stock'] ?? null)) {
      throw new DomainException('Авито вернуло противоречивые данные об остатках. Обновите статусы.');
    }
    $result[$id] = ['quantity'=>$r['quantity'],'multiple'=>$r['is_multiple'],'unlimited'=>$r['is_unlimited'],'out'=>$r['is_out_of_stock']];
  }
  ksort($result);
  return $result;
}

function avito_stock_scope(): string {
  if (!is_owner() || !avito_configured()) throw new DomainException('Для работы с остатками нужен доступ владельца и ключи Авито.');
  return hash('sha256',serialize([admin_user()['id'],shop_id('avito'),avito_credentials()]));
}

function avito_stock_review(array $post, callable $api): array {
  $scope = avito_stock_scope();
  $items = avito_stock_input($post);
  $ads = avito_stock_bindings($items);
  $when=time();
  $before = avito_stock_read($ads,$api);
  try { avito_stock_merge($before+array_fill_keys(array_keys($ads),null),avito_selection_account(),$when); }
  catch(Throwable $e) { log_err('Авито. Сводка остатков обновится при следующей проверке.'); }
  $updates = [];
  foreach ($ads as $remote=>$row) {
    if ($row['quantity']===null) continue;
    if (!isset($before[$remote])) { $updates=[]; break; }
    $updates[] = ['item_id'=>$remote,'quantity'=>$row['quantity']];
  }
  $nonce = '';
  unset($_SESSION['avito_stock_'.shop_id('avito')]);
  if ($updates) {
    avito_require_release();
    $nonce = bin2hex(random_bytes(24));
    $_SESSION['avito_stock_'.shop_id('avito')] = compact('scope','items','ads','before','updates','nonce') + ['expires'=>time()+600];
  }
  return compact('ads','before','updates','nonce');
}

function avito_stock_apply(string $nonce, callable $api): array {
  $scope = avito_stock_scope();
  avito_require_release();
  $plan = $_SESSION['avito_stock_'.shop_id('avito')] ?? null;
  if (!$plan || $plan['scope']!==$scope || $plan['expires']<time() || !hash_equals($plan['nonce'],$nonce)) {
    throw new DomainException('Подтверждение устарело. Проверьте остатки заново.');
  }
  unset($_SESSION['avito_stock_'.shop_id('avito')]);
  $lock = @fopen(shop_av_path('avito-stock.lock'),'c');
  if (!$lock) throw new DomainException('Не удалось подготовить запись остатков. Проверьте доступ к папке данных.');
  try {
    if (!flock($lock,LOCK_EX|LOCK_NB)) throw new DomainException('Остатки уже обновляются. Проверьте их позже.');
    $ads = $plan['ads'];
    $before = avito_stock_read($ads,$api);
    if ($before!==$plan['before'] || avito_stock_bindings($plan['items'])!==$ads) {
      throw new DomainException('Привязки или остатки изменились. Проверьте их заново.');
    }
    avito_require_release();
    $accepted = [];
    try {
      $reply = $api('PUT','/stock-management/1/stocks',['json'=>['stocks'=>$plan['updates']]]);
      foreach ($reply['stocks'] ?? [] as $r) {
        $id = $r['item_id'] ?? null;
        if (is_int($id) && isset($ads[$id])) $accepted[$id] = !isset($accepted[$id]) && ($r['success'] ?? false)===true && empty($r['errors']);
      }
    } catch (Throwable $e) {
      // The write may have reached Avito. Never retry a timed-out PUT blindly.
      avito_log('Ответ на изменение остатков не получен. Проверьте фактическое количество в Авито.','error');
    }
    try { $after = avito_stock_read($ads,$api); }
    catch (Throwable $e) { $after = []; }
    try { avito_stock_merge($after+array_fill_keys(array_keys($ads),null),avito_selection_account(),time()); }
    catch(Throwable $e) { log_err('Авито. Сводка остатков обновится при следующей проверке.'); }
    foreach ($plan['updates'] as $entry) {
      $id = $entry['item_id'];
      $status = !isset($accepted[$id]) ? 'нет ответа' : ($accepted[$id] ? 'принято' : 'не принято');
      avito_log('Остаток объявления №'.$id.' · передано '.$entry['quantity'].' · '.$status.' · доступно '.($after[$id]['quantity'] ?? 'неизвестно'));
    }
    return compact('ads','before','after','accepted');
  } finally { fclose($lock); }
}

/**
 * is_multiple and is_unlimited describe different things. Only the response
 * to /info can confirm them. In particular quantity=0 is not a write command
 * for unlimited stock. This cache is private, not part of the catalog or XML.
 */
function avito_stock_index(): array {
  $all=[];
  foreach(q_all("SELECT a.avito_id, a.product_id, p.sku, p.name
    FROM avito_items a JOIN products p ON p.id=a.product_id
    WHERE a.avito_status='active' AND a.avito_id>0 ORDER BY a.product_id") as $row){
    $id=filter_var($row['avito_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id) continue;
    // Keep an ambiguous listing in the count without picking either SKU.
    $all[$id]=isset($all[$id]) ? ['sku'=>'','name'=>'','product_id'=>0] : $row;
  }
  return $all;
}

function avito_stock_snapshot(): array {
  $file=shop_av_path('avito-multiple.json');
  if (!is_file($file)) return [];
  $data=json_decode((string)@file_get_contents($file),true);
  if (!is_array($data) || ($data['account']??'')!==avito_selection_account() || !is_array($data['items']??null)) return [];
  return $data['items'];
}

function avito_stock_merge(array $observations, string $account, int $at): void {
  if (!$observations || $account!==avito_selection_account()) return;
  $path=shop_av_path('avito-multiple.json');
  $guard=@fopen($path.'.lock','c');
  if (!$guard) return;
  $tmp=null;
  try {
    if (!flock($guard,LOCK_EX|LOCK_NB)) return;
    $active=avito_stock_index();
    $items=array_intersect_key(avito_stock_snapshot(),$active);
    foreach($observations as $id=>$state){
      if (!isset($active[$id]) || ($items[$id]['at']??0)>$at) continue;
      $items[$id]=['at'=>$at,'state'=>$state];
    }
    $json=json_encode(compact('account','items'),JSON_THROW_ON_ERROR);
    $tmp=tempnam(dirname($path),'multi-');
    if (!$tmp || file_put_contents($tmp,$json)!==strlen($json) || !rename($tmp,$path))
      throw new RuntimeException('Не удалось сохранить результат проверки наличия.');
    unset($GLOBALS['avito_multiple_snapshot']);
  } finally {
    if ($tmp && is_file($tmp)) @unlink($tmp);
    fclose($guard);
  }
}

/** At most 4 small reads per status job. New listings take priority.
 * A missing row is a checked but unknown flag. A transport error is not a check.
 */
function avito_stock_poll(callable $api): int {
  if (!avito_configured()) return 0;
  $account=avito_selection_account();
  $old=avito_stock_snapshot();
  $due=[];
  foreach(avito_stock_index() as $id=>$row){
    $at=(int)($old[$id]['at']??0);
    if ($at<=time()-86400 || $at>time()) $due[$id]=$at>time()?0:$at;
  }
  asort($due,SORT_NUMERIC);
  $observations=[];$at=time();$start=microtime(true);
  try {
    foreach(array_chunk(array_slice($due,0,40,true),10,true) as $batch){
      if ($observations) {
        if (microtime(true)-$start>=4) break;
        usleep(750000);
      }
      $states=avito_stock_read($batch,static function($method,$path,$opt)use($api){
        if ($method!=='POST' || $path!=='/stock-management/1/info') throw new LogicException('Read only');
        $opt['timeout']=4;
        $data=$api($method,$path,$opt);
        if ($data===[]) return ['stocks'=>[]]; // HTTP 2xx with no rows in this batch
        if (!is_array($data['stocks']??null) || !array_is_list($data['stocks'])) throw new DomainException('Не удалось проверить наличие на Авито.');
        return $data;
      });
      $observations+=($states+array_fill_keys(array_keys($batch),null));
    }
  } finally { avito_stock_merge($observations,$account,$at); }
  return count($observations);
}

function avito_stock_summary(): array {
  $saved=avito_stock_snapshot(); $data=[];
  $counts=['on'=>0,'off'=>0,'missing'=>0,'pending'=>0,'unlimited'=>0,'out'=>0];
  foreach (avito_stock_index() as $id=>$entry){
    $result=avito_multiple_status($saved[$id]??null);
    $key=$result['key'];$s=$result['state'];
    ++$counts[$key];
    if ($key==='on' && !empty($s['unlimited']) && empty($s['out'])) ++$counts['unlimited'];
    if (!empty($s['out'])) ++$counts['out'];
    $data[$id]=$entry+$result;
  }
  return ['counts'=>$counts,'rows'=>$data];
}

function avito_stock_export(array $rows): never {
  require_once APP_DIR.'/lib/xlsx.php';
  $out=new AdminTableExport('avito-stock-'.date('Y-m-d'),'Наличие',
    ['Артикул сайта','Номер на Авито','Несколько штук в наличии','Доступно по данным Авито','Проверено, МСК','Название']);
  foreach(['off'=>'Выключено','missing'=>'Авито не сообщило','pending'=>'Ожидает проверки','on'=>'Включено'] as $key=>$label){
    foreach($rows as $id=>$row) {
      if ($row['key']!==$key) continue;
      $s=$row['state'];
      $available=match(true) {
        $s===null=>'Нет данных',
        $s['out']=>'Закончилось',
        $s['unlimited']=>'Без ограничения',
        default=>$s['quantity'].' шт.',
      };
      $out->row([$row['sku'],(string)$id,$label,$available,$row['at']?gmdate('d.m.Y H:i',$row['at']+10800):'',$row['name']]);
    }
  }
  $out->download();
}

/** One saved observation per listing. An omitted API row is not a negative answer. */
function avito_multiple_filter(mixed $value): string {
  return in_array($value,['','on','off','unlimited','counted','out','missing','pending','unconfirmed'],true) ? $value : 'invalid';
}
function avito_multiple_status(?array $observation): array {
  $at=(int)($observation['at']??0);
  $s=$observation['state']??null;
  $now=time();
  $key=match(true) {
    $at<$now-172800 || $at>$now=>'pending',
    !is_bool($s['multiple']??null)=>'missing',
    $s['multiple']=>'on',
    default=>'off',
  };
  if ($key==='pending' || $key==='missing') $s=null;
  return ['key'=>$key,'state'=>$s,'at'=>$key==='pending'?null:$at];
}
function avito_multiple_matches(string $filter, ?array $item, array $saved): bool {
  if ($filter==='') return true;
  $id=(int)($item['avito_id']??0);
  if ($id<1 || ($item['avito_status']??'')!=='active') return false;
  $result=avito_multiple_status($saved[$id]??null);
  $state=$result['state'];
  return match ($filter) {
    'on','off','missing','pending'=>$filter===$result['key'],
    'unconfirmed'=>$result['key']!=='on',
    'unlimited'=>$result['key']==='on' && !empty($state['unlimited']) && empty($state['out']),
    'counted'=>$result['key']==='on' && empty($state['unlimited']) && empty($state['out']),
    'out'=>!empty($state['out']),
    default=>false,
  };
}

/** Reuse the same shop snapshot throughout one request, including bulk preflight. */
function avito_multiple_snapshot(): array {
  return $GLOBALS['avito_multiple_snapshot'][shop_id('avito')]??=avito_stock_snapshot();
}

function avito_multiple_label(array $item): string {
  $id=(int)($item['avito_id']??0);
  if ($id<1 || ($item['avito_status']??'')!=='active') return '';
  $result=avito_multiple_status(avito_multiple_snapshot()[$id]??null);
  $s=$result['state'];
  return match(true) {
    $result['key']==='pending'=>'Отметка ждёт проверки',
    $result['key']==='missing'=>'Нет данных об отметке',
    !empty($s['out'])=>'Товар закончился · отметка '.($s['multiple']?'включена':'выключена'),
    !$s['multiple']=>'Несколько штук · выключено'.($s['unlimited']?'':' · доступно '.(int)$s['quantity'].' шт.'),
    $s['unlimited']=>'Несколько штук · без ограничения',
    default=>'Несколько штук · доступно '.(int)$s['quantity'].' шт.',
  };
}

/** One authenticated chunk of up to ten active ads, keyed only by local IDs. */
function avito_multiple_recheck(array $ids, callable $api): array {
  if (!is_owner() || !avito_configured()) throw new DomainException('Откройте кабинет владельца и проверьте подключение Авито.');
  if (!$ids || count($ids)>10) throw new DomainException('За один запрос можно проверить до 10 объявлений.');
  $wanted=[];
  foreach ($ids as $raw) {
    $id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id || isset($wanted[$id])) throw new DomainException('Проверьте выбор товаров.');
    $wanted[$id]=true;
  }
  $ads=[];
  foreach(avito_stock_index() as $remote=>$row)
    if(isset($wanted[(int)$row['product_id']]))$ads[$remote]=true;
  $skipped=count($ids)-count($ads);
  $response=[];
  if($ads) {
    $account=avito_selection_account();$at=time();
    $response=avito_stock_read($ads,static function($method,$path,$opt)use($api){
      if($method!=='POST'||$path!=='/stock-management/1/info')throw new LogicException('Read only');
      $data=$api($method,$path,['timeout'=>10]+$opt);
      if($data===[])return ['stocks'=>[]];
      if(!is_array($data['stocks']??null)||!array_is_list($data['stocks'])) throw new DomainException('Авито не вернуло список остатков. Повторите проверку позже.');
      return $data;
    });
    $fresh=$response+array_fill_keys(array_keys($ads),null);
    avito_stock_merge($fresh,$account,$at);
    $actual=avito_stock_snapshot();
    foreach($ads as $remote=>$_)
      if (($actual[$remote]['at']??0)<$at || ($actual[$remote]['state']??null)!=$fresh[$remote])
        throw new DomainException('Сведения обновляются. Откройте список заново.');
  }
  $on=count(array_filter($response,static fn($r)=>$r['multiple']));
  return ['on'=>$on,'off'=>count($response)-$on,'missing'=>count($ads)-count($response),'skipped'=>$skipped];
}

/**
 * One absolute quantity for an explicit list. Never build an XML feed or
 * replenish on a timer. The server alone resolves and pins Avito item IDs.
 */
function avito_group_stock_selection(array $post): array {
  $qty=$post['quantity']??null;
  if (!is_string($qty) || !preg_match('~^(?:0|[1-9][0-9]{0,5})$~D',$qty))
    throw new DomainException('Укажите целое число от 0 до 999 999.');
  $raw=$post['picked']??null;
  if (!is_string($raw) || strlen($raw)>3000000 || !is_array($rows=json_decode($raw,true,5)) ||
      !$rows || !array_is_list($rows) || count($rows)>20000) throw new DomainException('Выберите товары заново.');
  $picked=[];
  foreach ($rows as $item) {
    if (!is_array($item) || !array_is_list($item) || count($item)!==3 || !is_int($item[0]) || $item[0]<1 ||
        isset($picked[$item[0]]) || !is_string($item[1]) || !is_int($item[2]) || $item[2]<0)
      throw new DomainException('Проверьте выбранные товары. Обновите список, если в нём есть повторы.');
    $picked[$item[0]]=[$item[1],$item[2]];
  }
  return [$picked,(int)$qty];
}

/** Recheck SKU, shop, source, category visibility and both sides of the binding
 * at review and again just before each PUT. A bad row never widens the target. */
function avito_group_stock_targets(array $picked,int $qty,array $filters,array &$skip,?array $index=null,?array &$order=null): array {
  $settings=avito_settings();
  $targets=[];
  $active=avito_stock_index();
  foreach (array_chunk($picked,200,true) as $part) {
    $ids=array_keys($part);
    $ads=array_column(q_all('SELECT product_id,avito_id,avito_status,excluded,ad_id,in_feed,feed_at,removed_at,messages FROM avito_items WHERE product_id IN ('.
      implode(',',array_map('intval',$ids)).')'),null,'product_id');
    $products=products_all(false,true,$ids,false);
    foreach ($part as $id=>$row) {
      [$sku,$remote]=$row;
      $ad=$ads[$id]??null;
      $product=$products[$id]??null;
      $why=match(true) {
        !$remote || !$ad || $ad['avito_status']!=='active'=>'Нет активного объявления',
        !empty($ad['excluded'])=>'Исключено из выгрузки',
        !$product || !shop_source_matches($product,$settings)=>'Товар скрыт или относится к другому магазину',
        $index!==null && (!isset($index[$id]) || !$index[$id][3])=>'Товар вышел из выборки. Обновите список',
        $product['sku']!==$sku || (int)$ad['avito_id']!==$remote || ($active[$remote]['product_id']??0)!=$id ||
          (isset($row[2]) && $row[2]!==$ad['ad_id'])=>'Изменилась привязка. Обновите статусы',
        $qty>0 && is_numeric($product['stock_text']??null) && (int)$product['stock_text']<$qty=>'На сайте указано меньше. Сверьте складской остаток',
        default=>'',
      };
      if ($why==='') {
        try { avito_check_selection($filters,$product,$ad); }
        catch (AvitoBuildBusy $e) { $why='Товар вышел из выборки. Обновите список'; }
      }
      if ($why!=='') { $skip[$id]=$why; continue; }
      $special=$qty>0 && ($product['stock']!=='in' || $settings['availability']==='Под заказ');
      if ($special && empty($row[3])) {
        if ($order!==null) $order[$id]=[$sku,$remote,$ad['ad_id'],true];
        else $skip[$id]='Изменилось наличие на сайте. Проверьте товар';
        continue;
      }
      $targets[$id]=[$sku,$remote,$ad['ad_id'],$special];
    }
  }
  return $targets;
}

function avito_group_stock_save(array $job): void {
  $path=shop_av_path('avito-stock-batch.json');
  $data=json_encode($job,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  $tmp=tempnam(dirname($path),'stocks-');
  if (!$tmp) throw new RuntimeException('stock storage');
  try {
    if (file_put_contents($tmp,$data)!==strlen($data) || !rename($tmp,$path)) throw new RuntimeException('stock journal');
  } finally { if (is_file($tmp)) @unlink($tmp); }
}

function avito_group_stock_view(array $job,bool $full=false): array {
  $summary=array_count_values(array_column($job['results'],'state'));
  $remaining=count($job['pending'])+count($job['verify']);
  $total=count($job['targets']);
  $out=['created'=>$job['created'],'phase'=>$job['phase'],'quantity'=>$job['qty'],'total'=>$total,'done'=>$total-$remaining,
    'skipped'=>count($job['skip']),'counts'=>$summary,'accepted'=>count(array_filter($job['results'],static fn($r)=>$r['accepted']===true)),
    'token'=>$job['token'],'halt'=>$job['halt']??'','page'=>$job['page'],'checking'=>count($job['verify']),'wait'=>0];
  if ($job['phase']==='running') {
    $next=$job['verify'] ? $job['nextInfo'] : $job['nextPage'];
    $out['wait']=max(0,(int)ceil(($next-microtime(true))*1000));
  }
  if ($full || $job['phase']!=='running') {
    $out['reasons']=$job['skip'];
    $out['order']=array_keys($job['order']);
    $out['pending']=$job['pending'];
    $out['items']=$job['labels'];
    $out['results']=$job['results'];
  }
  return $out;
}

function avito_group_stock_plan(array $post,array $index,array $filters,string $scope): array {
  [$picked,$qty]=avito_group_stock_selection($post);
  $skip=$order=[];
  $targets=avito_group_stock_targets($picked,$qty,$filters,$skip,$index,$order);
  $labels=[];
  foreach ($picked as $id=>[$sku,$remote]) $labels[$id]=$sku!==''?$sku:'Товар №'.$id;
  $pending=array_keys($targets);
  return compact('qty','targets','pending','skip','order','scope','labels','filters')+
    ['created'=>time(),'phase'=>'ready','token'=>bin2hex(random_bytes(24)),'expires'=>time()+600,
     'direct'=>count($pending)<=30,'page'=>0,'nextPage'=>0,'nextInfo'=>0,'verify'=>[],'results'=>[]];
}

/** Query small selections by ID. Larger selections use the active list, 99 at a time.
 * An omitted stock row does not prevent the owner setting an explicit count.
 * An omitted or withdrawn Core listing must never receive a write. */
function avito_group_stock_live(array &$job,callable $api): array {
  $found=[];
  if ($job['direct']) {
    if (!isset($job['uid'])) {
      $job['uid']=filter_var($api('GET','/core/v1/accounts/self',['timeout'=>8])['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
      if (!$job['uid']) throw new DomainException('Обновите подключение к кабинету Авито.');
    }
    foreach(array_slice($job['pending'],0,5) as $i=>$id) {
      [$sku,$remote,$external]=$job['targets'][$id];
      if ($i) usleep(150000);
      try { $item=$api('GET','/core/v1/accounts/'.$job['uid'].'/items/'.$remote.'/', ['timeout'=>5]); }
      catch (AvitoError $e) { if ($e->getCode()!==404) throw $e; $item=[]; }
      if (($item['status']??'')!=='active') $job['skip'][$id]='Авито не подтвердил активное объявление. Обновите статусы';
      elseif (!empty($item['autoload_item_id']) && (string)$item['autoload_item_id']!==(string)$external)
        $job['skip'][$id]='На Авито другой ID выгрузки. Проверьте привязку';
      else $found[$id]=$job['targets'][$id];
    }
    $job['pending']=array_slice($job['pending'],min(5,count($job['pending'])));
    return $found;
  }
  $page=++$job['page'];
  $rows=$api('GET','/core/v1/items?status=active&per_page=99&page='.$page,['timeout'=>12])['resources']??null;
  if (!is_array($rows) || !array_is_list($rows) || count($rows)>99)
    throw new DomainException('Авито не вернул список активных объявлений. Обновите статусы.');
  $job['nextPage']=microtime(true)+2.6;
  $live=[];
  foreach ($rows as $row) {
    $remote=filter_var($row['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($remote && ($row['status']??null)==='active') $live[$remote]=true;
  }
  $pending=[];
  foreach ($job['pending'] as $id) {
    if (isset($live[$job['targets'][$id][1]])) $found[$id]=$job['targets'][$id];
    elseif (count($rows)<99 || $page>=200) $job['skip'][$id]='Авито не подтвердил активное объявление. Обновите статусы';
    else $pending[]=$id;
  }
  $job['pending']=$pending;
  return $found;
}

/** Claim the whole chunk durably BEFORE calling PUT. If the connection breaks,
 * the next request can only read these IDs. Never retry a write on timeout. */
function avito_group_stock_send(array &$job,array $found,callable $api): void {
  if (!$found) return;
  $safe=avito_group_stock_targets($found,$job['qty'],$job['filters'],$job['skip']);
  $updates=[];$byRemote=[];
  foreach ($safe as $id=>[$sku,$remote]) {
    $byRemote[$remote]=$id;
    $updates[]=['item_id'=>$remote,'quantity'=>$job['qty']];
    $job['verify'][]=$id;
    $job['results'][$id]=['accepted'=>null,'state'=>'unknown','note'=>'Нет подтверждения приёма'];
  }
  if (!$updates) return;
  avito_require_release();
  avito_group_stock_save($job);
  try {
    $reply=$api('PUT','/stock-management/1/stocks',['json'=>['stocks'=>$updates],'timeout'=>15]);
    $seen=[];
    foreach ($reply['stocks']??[] as $r) {
      $remote=$r['item_id']??null;
      if (!is_int($remote) || !isset($byRemote[$remote])) continue;
      $id=$byRemote[$remote];
      $accepted=!isset($seen[$remote]) && is_bool($r['success']??null)
        ? ($r['success'] && empty($r['errors'])) : null;
      $seen[$remote]=true;
      if ($accepted===null) { $job['results'][$id]=['accepted'=>null,'state'=>'unknown','note'=>'Противоречивый ответ Авито']; continue; }
      $error=is_string($r['errors'][0]??null)?mb_substr(trim($r['errors'][0]),0,140):'';
      $job['results'][$id]=['accepted'=>$accepted,'state'=>$accepted?'waiting':'rejected',
        'note'=>$accepted?'Авито принял количество':($error?:'Авито отклонил изменение. Проверьте доступ к остаткам')];
    }
  } catch (Throwable $e) {
    $code=(int)$e->getCode();
    $note=match($code) {
      401,403=>'Нет доступа к остаткам. Проверьте права ключей Авито',
      429=>'Лимит Авито. Сначала проверьте остатки, затем повторите позже',
      default=>'Нет ответа на отправку. Сверьте остаток перед повтором',
    };
    foreach ($byRemote as $id) $job['results'][$id]['note']=$note;
    $job['halt']=$note;
  }
  $job['nextInfo']=microtime(true)+0.75;
  avito_log('Остатки · владелец №'.(int)admin_user()['id'].' · по '.$job['qty'].' шт. · отправлено запросом '.count($updates).' · принято '.
    count(array_filter($byRemote,static fn($id)=>$job['results'][$id]['accepted']===true)).' · ID Авито '.implode(',',array_keys($byRemote)));
}

function avito_group_stock_verify(array &$job,callable $api): void {
  $ids=array_slice($job['verify'],0,10);
  $batch=[];
  foreach ($ids as $id) $batch[$job['targets'][$id][1]]=$id;
  $at=time();
  try {
    $states=avito_stock_read($batch,static function($method,$path,$opt) use ($api) {
      $response=$api($method,$path,$opt+['timeout'=>10]);
      if ($response!==[] && (!is_array($response['stocks']??null) || !array_is_list($response['stocks'])))
        throw new DomainException('Неполный ответ Авито.');
      return $response;
    });
  } catch (Throwable $e) {
    $states=[];
    if (in_array((int)$e->getCode(),[401,403,429],true)) $job['halt']='Проверка прервана. Сверьте остатки на Авито перед повтором.';
  }
  try { avito_stock_merge($states+array_fill_keys(array_keys($batch),null),avito_selection_account(),$at); }
  catch(Throwable $e) { log_err('Авито. Не удалось записать сводку остатков.'); }
  foreach ($batch as $remote=>$id) {
    $s=$states[$remote]??null;
    $match=$s && !$s['unlimited'] && $s['quantity']===$job['qty'] && $s['out']===($job['qty']===0);
    $r=$job['results'][$id];
    if ($r['accepted']===true) $r['state']=$match?'confirmed':($s?'different':'unknown');
    $r['actual']=$s;
    $job['results'][$id]=$r;
  }
  $job['verify']=array_slice($job['verify'],count($ids));
  $job['nextInfo']=microtime(true)+0.75;
}

/** One operation per shop. Only the owner who reviewed it can advance it.
 * A fresh token is required for every step and the client cannot supply a
 * different quantity or add any IDs after confirmation. */
function avito_group_stock(string $action,array $post,callable $api,?callable $list=null): array {
  $scope=hash('sha256',avito_stock_scope().avito_selection_account());
  $lock=fopen(shop_av_path('avito-stock.lock'),'c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new DomainException('Идёт другое обновление. Проверьте результат через несколько секунд.');
  try {
    $path=shop_av_path('avito-stock-batch.json');
    $job=is_file($path)?json_decode(file_get_contents($path),true,30,JSON_THROW_ON_ERROR):null;
    $valid=$job && ($job['scope']??null)===$scope;
    if ($action==='status') {
      if ($valid && $job['phase']==='ready') $job=$job['previous']??null;
      return $job && $job['scope']===$scope ? avito_group_stock_view($job,true):['phase'=>'empty'];
    }
    if ($action==='plan') {
      avito_require_release();
      if (($job['phase']??null)==='running' && $job['expires']>=time())
        throw new DomainException('Уже идёт отправка. Откройте «Последняя операция», чтобы продолжить или остановить её.');
      $previous=$job;
      avito_group_stock_selection($post);
      [$index,$filters]=$list();
      $job=avito_group_stock_plan($post,$index,$filters,$scope);
      if ($job['targets'] || $job['order']) {
        if ($valid) {
          if (in_array($previous['phase'],['done','stopped'],true)) $job['previous']=$previous;
          elseif (!empty($previous['previous'])) $job['previous']=$previous['previous'];
        }
        avito_group_stock_save($job);
      }
      return avito_group_stock_view($job);
    }
    if (!$valid || !in_array($job['phase'],['running','ready'],true) ||
        !is_string($post['token']??null) || !hash_equals($job['token'],$post['token']))
      throw new DomainException('Эта операция уже изменилась. Откройте «Последняя операция» и сверьте результат.');
    if ($action==='stop' && $job['phase']==='running' && $job['verify'] && $job['expires']>=time()) {
      // Drain readbacks for already sent IDs, without starting another PUT.
      $job['token']=bin2hex(random_bytes(24));
      $job['halt']='Остановлено. Остальные товары не отправлены.';
      avito_group_stock_save($job);
      return avito_group_stock_view($job);
    }
    $job['token']=bin2hex(random_bytes(24));
    if ($action==='stop' && $job['phase']==='running') {
      $job['phase']='stopped';
    } else {
      avito_require_release();
      if ($job['expires']<time() && !$job['verify']) throw new DomainException('Время подтверждения истекло. Проверьте выбор заново.');
      if ($job['phase']==='ready') {
        $include=($post['order']??'')==='yes';
        $expected=count($job['targets'])+($include?count($job['order']):0);
        if (!$expected || $action!=='send' || ($post['quantity']??null)!==(string)$job['qty'] || ($post['total']??null)!==(string)$expected ||
            ($job['qty']===0 && ($post['zero']??'')!=='yes'))
          throw new DomainException('Проверьте количество и подтвердите отправку.');
        if ($include) $job['targets']+=$job['order'];
        else foreach ($job['order'] as $id=>$_) $job['skip'][$id]='Под заказ. Наличие не подтверждено';
        unset($job['previous']);
        $job['pending']=array_keys($job['targets']);
        $job['direct']=count($job['pending'])<=30;
        $job['order']=[];
        $job['phase']='running';
      } elseif ($action!=='step') throw new DomainException('Отправка уже началась. Проверьте результат.');
      if ($job['expires']<time()) $job['halt']='Операция устарела. Остальные товары не отправлены.';
      $job['expires']=time()+300;
      $next=$job['verify']?$job['nextInfo']:$job['nextPage'];
      if ($next>microtime(true)) return avito_group_stock_view(array_replace($job,['token'=>$post['token']]));
      if ($job['verify']) avito_group_stock_verify($job,$api);
      else {
        $found=avito_group_stock_live($job,$api);
        avito_group_stock_send($job,$found,$api);
      }
      if (!empty($job['halt']) && !$job['verify']) $job['phase']='stopped';
      elseif (!$job['verify'] && !$job['pending']) $job['phase']='done';
    }
    avito_group_stock_save($job);
    return avito_group_stock_view($job);
  } finally { fclose($lock); }
}
