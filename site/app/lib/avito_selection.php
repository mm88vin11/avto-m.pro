<?php
if (!defined('AVTOM')) exit;
require_once __DIR__.'/avito_equivalence.php';

/** Accept lossless decimal strings from versioned API responses. Do not
 * coerce floats, leading zeroes, signed IDs, scientific notation or overflow. */
function avito_selection_number(mixed $value): ?int {
  if (is_int($value) && $value>=0) return $value;
  if (is_string($value) && ctype_digit($value) && (string)(int)$value===$value) return (int)$value;
  return null;
}

/** A profile launch is never a per-item API. Bind the review to the latest
 * submitted file, including spreadsheets edited outside the website. */
function avito_selection_latest(callable $api): array {
  $r=$api('GET','/autoload/v4/uploads?perPage=5&page=1',['timeout'=>10]);
  $rows=$r['uploads']??null;
  if (!is_array($rows) || !array_is_list($rows) || !$rows) throw new AvitoBuildBusy('Авито не вернуло историю. Нужна предыдущая загрузка для сверки.');
  $first=$rows[0];
  $latest=avito_selection_number($first['upload_id']??null);
  foreach ($rows as $i=>$r) {
    $id=avito_selection_number($r['upload_id']??null);
    if (!$id || ($i && $id>=$latest))
      throw new AvitoBuildBusy('Не удалось определить последнюю загрузку Авито.');
  }
  $count=avito_selection_number($first['stats']['count']??null);
  if (!in_array($first['status']??'',['success','success_warning','processing'],true)
      || !in_array($first['source']??'',['Url','OpenAPI','OnlineTables'],true)
      || !is_array($first['feed_urls']??null) || count($first['feed_urls'])!==1 || $count===null)
    throw new AvitoBuildBusy('Нужна завершённая загрузка одного файла или онлайн-таблицы. Проверьте историю Авито.');
  $first['upload_id']=$latest;
  $first['stats']['count']=$count;
  return $first;
}

function avito_selection_identity(array $upload): array {
  return [$upload['upload_id'],$upload['source'],$upload['stats']['count'],$upload['status']];
}

/** Ignore only XML transport differences. All tags, content, ordering and
 * significant whitespace must still match. Do not parse arbitrary entities. */
function avito_archive_digest(string $path): string {
  $raw=file_get_contents($path);
  if ($raw===false || $raw==='') throw new AvitoBuildBusy('Пустой файл в архиве Авито.');
  if (str_starts_with($raw,"\xEF\xBB\xBF")) $raw=substr($raw,3);
  return hash('sha256',rtrim(str_replace("\r\n","\n",$raw)," \t\n\r"));
}

/**
 * Transfer only explicit values from the authenticated OnlineTables snapshot.
 * This is a per-listing XML baseline, never a catalogue or document approval.
 * Core remains authoritative for the live title and price.
 */
function avito_table_preserve(array $rows,array $ads,array $diff,array $selected): array {
  if (array_diff_key($ads,$rows) || array_diff_key($rows,$ads))
    throw new AvitoBuildBusy('Состав объявлений в таблице Авито изменился. Сверьте добавленные и снятые объявления в истории.');
  $out=[];
  foreach ($diff as $key=>$fields) {
    if (isset($selected[$key]))
      throw new AvitoBuildBusy('На Авито изменено выбранное объявление '.$key.'. Сначала сверьте его в разделе «Правки на Авито» или снимите с него галочку.');
    $msg='В общем файле Авито изменились данные вне выбора ('.$key.'). ';
    $a=$ads[$key]??[];$r=$rows[$key]??[];
    if (($a['Id']??null)!==$key || ($r['Id']??null)!==$key || !preg_match('~^avtom-[1-9][0-9]*$~D',(string)$key)
        || empty($a['OEM']) || $a['OEM']!==($r['OEM']??null))
      throw new AvitoBuildBusy($msg.'Не совпал ID или номер детали. Проверьте привязку.');
    $changes=[];
    foreach ($fields as $tag) {
      $v=$r[$tag==='NoDocuments'?'Документы не нужны':$tag]??null;
      if ($tag==='TNVED' || $tag==='OKPD2') {
        $v=is_string($v)?avito_code_value($tag,$v):'';
        if (!$v || $v==='Не требуется') throw new AvitoBuildBusy($msg.'Проверьте код '.$tag.' в таблице.');
      } elseif ($tag==='NoDocuments') {
        if ($v==='') $v=null;
        elseif ($v!=='Подтверждаю') throw new AvitoBuildBusy($msg.'Не удалось проверить отметку о документах.');
      } elseif ($tag==='Description') {
        if (!is_string($v) || trim($v)==='' || mb_strlen($v)>AVITO_DESC_MAX || !mb_check_encoding($v,'UTF-8')
            || preg_match('~[\x00-\x08\x0b\x0c\x0e-\x1f]|\]\]>|</?Ad>~u',$v))
          throw new AvitoBuildBusy($msg.'Проверьте текст описания в таблице.');
        $v=str_replace("\r\n","\n",$v);
      } elseif ($tag==='Title' || $tag==='Price') {
        // Check the table itself, then replace with the value read from Core.
        if (!is_string($v) || trim($v)==='' || ($tag==='Price' && !avito_selection_number($v))
            || ($tag==='Title' && (mb_strlen($v)>AVITO_TITLE_MAX || preg_match('~[<>[:cntrl:]]~u',$v))))
          throw new AvitoBuildBusy($msg.'Проверьте цену и название.');
      } else throw new AvitoBuildBusy($msg.'Сверьте поле «'.$tag.'» в разделе «Правки на Авито». Выбранные товары не менялись.');
      if ($v===null) unset($a[$tag]); else $a[$tag]=$v;
      $changes[$tag]=$v;
    }
    if (!$changes || avito_equivalent_rows([$key=>$r],[$key=>$a]))
      throw new AvitoBuildBusy($msg.'Не удалось подтвердить все поля строки. Проверьте столбцы в таблице.');
    $out[$key]=$changes;
  }
  return $out;
}

/** Trust only an archived copy supplied by Avito, never a user-supplied URL. */
function avito_selection_archive(array $upload,string $path,array $ids): array {
  if ($upload['source']==='OnlineTables') {
    $rows=avito_online_read($upload);
    $ads=avito_previous_ads($path,$ids,[]);
    return avito_equivalent_rows($rows,array_map(static fn($r)=>$r['ad'],$ads));
  }
  return avito_archive_file($upload,static function(string $archive) use ($path,$ids):array {
    if (count($ids)<(int)setting_raw('avito_feed')['count']) {
      $old=avito_selection_bytes($archive,count($ids));
      $current=avito_selection_bytes($path,(int)setting_raw('avito_feed')['count']);
      $saved=array_intersect_key($current,array_fill_keys($ids,true));
      if (count($saved)!==count($ids) || $old!==$saved)
        throw new AvitoBuildBusy('Архив Авито не совпадает с ранее отправленными объявлениями.');
      return [];
    }
    if (!hash_equals(hash_file('sha256',$path),hash_file('sha256',$archive))
        && !hash_equals(avito_archive_digest($path),avito_archive_digest($archive)))
      throw new AvitoBuildBusy('Последний XML Авито отличается от файла сайта. Сверьте предыдущую загрузку. Ничего не отправлено.');
    return [];
  });
}

function avito_selection_source(callable $api): array {
  $s=avito_source_state($api,avito_feed_url(),avito_profile_manual());
  if ($s['state']!=='verified' || !empty($s['other_feeds']) || empty($s['autoload_enabled']))
    throw new AvitoBuildBusy('Нужна одна подтверждённая ссылка сайта в профиле Авито. '.$s['message']);
  return $s;
}

function avito_selection_pending(): array {
  return q_all("SELECT a.product_id,a.ad_id,p.sku FROM avito_items a JOIN products p ON p.id=a.product_id
    WHERE a.in_feed=1 AND coalesce(a.avito_id,'')='' AND coalesce(a.avito_status,'')='' AND a.removed_at IS NULL ORDER BY a.product_id");
}

// Also check selected listings outside the existing file. A shared public ID
// would let a selected listing overwrite a different seller item.
function avito_selection_unique_links(array $chosen): void {
  $selected=array_fill_keys($chosen,true);
  $seen=[];
  foreach (q_all("SELECT product_id,avito_id,in_feed FROM avito_items WHERE avito_id IS NOT NULL AND avito_id<>''") as $row) {
    $id=(string)$row['avito_id'];
    $relevant=$row['in_feed'] || isset($selected[$row['product_id']]);
    if (isset($seen[$id]) && ($relevant || $seen[$id]))
      throw new AvitoBuildBusy('Номер объявления '.$id.' связан с несколькими товарами. Проверьте привязки перед отправкой.');
    $seen[$id]=$relevant;
  }
}

/** Only Avito's explicit daily edit-limit alarm permits a byte-identical retry.
 * Ignore unrelated warnings, dates from free text and unknown time zones. */
function avito_edit_limit(array $item): int {
  if (($item['avito_status']??'')!=='active') return 0;
  if (isset($item['edit_until'])) return (int)$item['edit_until'];
  $notes=$item['messages']??[];
  if (is_string($notes)) $notes=json_decode($notes,true);
  if (!is_array($notes)) return 0;
  $until=0;
  foreach ($notes as $m) {
    if (($m['type']??'')!=='alarm') continue;
    $text=strip_tags(($m['title']??'').' '.($m['description']??$m['text']??''));
    if (!str_contains($text,'превышено количество редактирований')
        || !preg_match('~доступно уже в\s+(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}) UTC\+0?3:00\b~u',$text,$found)) continue;
    $date=DateTimeImmutable::createFromFormat('!d.m.Y H:i:s',$found[1],new DateTimeZone('Europe/Moscow'));
    if ($date && $date->format('d.m.Y H:i:s')===$found[1]) $until=max($until,$date->getTimestamp());
  }
  return $until;
}

function avito_retry_proof(callable $api,array $u,array $rows,array $chosen): array {
  if ($u['source']!=='OpenAPI' || $u['status']!=='success_warning')
    throw new AvitoBuildBusy('Для повтора нужен завершённый отчёт Авито с замечаниями по последней отправке с сайта.');
  $report=avito_report_snapshot($api,'current');
  if (($report['id']??null)!==$u['upload_id'] || count($report['items'])!==count($rows))
    throw new AvitoBuildBusy('Авито не подтвердил состав последней загрузки.');
  $limits=[];
  foreach ($rows as $row) {
    $item=$report['items'][$row['ad_id']]??[];
    if (($item['avito_status']??'')!=='active' || (string)($item['avito_id']??'')!==(string)$row['avito_id'])
      throw new AvitoBuildBusy('Изменилась привязка или статус объявления. Обновите статусы.');
    if ($until=avito_edit_limit($item)) $limits[$row['product_id']]=$until;
  }
  if (!$limits || array_diff_key($limits,$chosen) || array_diff_key($chosen,$limits))
    throw new AvitoBuildBusy('Обновите статусы и отметьте всю группу «Лимит правок». Авито повторно читает весь XML.');
  if (max($limits)>time()) throw new AvitoBuildBusy('Повторите после '.(new DateTimeImmutable('@'.max($limits)))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s').' мск. До этого времени Авито ограничивает правки.');
  return $limits;
}

/** Stable, server-side allowlist. The canonical string is captured by both
 * the review digest and the second, independent account check. */
function avito_edit_fields(): array {
  return ['price'=>'Цена','title'=>'Название','description'=>'Описание','images'=>'Фотографии',
    'codes'=>'ТН ВЭД и ОКПД 2','numbers'=>'Артикул и OEM','cars'=>'Совместимость'];
}
function avito_edit_token(array $fields,string $source): string {
  if (!$fields || !array_is_list($fields) || count($fields)>count(avito_edit_fields()))
    throw new DomainException('Отметьте хотя бы одно поле для обновления.');
  $seen=[];
  foreach ($fields as $field) {
    if (!is_string($field) || !isset(avito_edit_fields()[$field]) || isset($seen[$field]))
      throw new DomainException('Проверьте список полей.');
    $seen[$field]=true;
  }
  if (isset($seen['price']) ? !isset(avito_selection_price_labels()[$source]) : $source!=='')
    throw new DomainException('Выберите один источник цены.');
  return 'edit:'.implode(',',array_keys(array_intersect_key(avito_edit_fields(),$seen))).':'.$source;
}
function avito_edit_options(string $token): array {
  if (!str_starts_with($token,'edit:')) return [];
  $parts=explode(':',$token);
  if (count($parts)!==3 || avito_edit_token(explode(',',$parts[1]),$parts[2])!==$token)
    throw new DomainException('Настройки обновления изменились. Выберите поля заново.');
  return array_fill_keys(explode(',',$parts[1]),true)+['source'=>$parts[2]];
}
function avito_edit_group(string $tag): string {
  return match($tag) {
    'Title'=>'title','Price'=>'price','Images'=>'images','Description'=>'description',
    'OEM','OriginalOEM','PartNumber','OriginalNumber'=>'numbers','CompatibleCars'=>'cars',
    default=>in_array(mp_regulatory_kind($tag),['TNVED','OKPD2'],true) ? 'codes' : ''
  };
}

// Track all prices and titles read from Core, including those identical to
// the previous file. The full XML can take minutes to render on shared hosting.
function avito_core_seal(array $ids,array $live): string {
  $values=[];
  foreach ($ids as $id) {
    $row=$live[$id]??[];
    $price=avito_selection_number($row['price']??null);
    $title=$row['title']??null;
    if (($row['status']??null)!=='active' || !$price || $price>10000000 || !is_string($title) || trim($title)==='')
      throw new AvitoBuildBusy('Авито не подтвердил цену, название или активность объявления №'.$id.'. Дождитесь обновления статусов.');
    $values[$id]=[$price,trim($title,' ')];
  }
  return hash('sha256',serialize($values));
}

/** A confirmed manual upload grants access only to these bytes. Unlike the
 * scheduled catalogue, this file must not change after a status poll, dirty
 * flag, or date rollover. Always enforce the original deadline and documents. */
function avito_verified_file(string $hash): bool {
  $m=setting_raw('avito_feed');
  $path=shop_av_path('avito-feed.xml');
  clearstatcache(true,$path);
  return $hash!=='' && $hash===($m['checksum']??null) && is_file($path)
    && filesize($path)===($m['size']??-1) && (($m['generator']??'')===APP_VERSION || (in_array($m['generator']??'',['2.24.5','2.24.6','2.24.7'],true) && avito_selection_window()))
    && ($m['documents_until']??PHP_INT_MAX)>time() && !setting_raw('avito_feed_error')
    && is_array($m['manual_codes']??null) && hash_file('sha256',$path)===$hash;
}

/** Never use a receipt from the preview session. The submit handler passes a
 * request-local receipt only after a new, successful Core and archive read. */
function avito_core_recent(array $proof,?array $receipt): bool {
  $age=hrtime(true)-($receipt['at']??0);
  return $age>=0 && $age<=8000000000 && ($receipt['request']??null)===($_SERVER['REQUEST_TIME_FLOAT']??false)
    && ($receipt['proof']??null)===hash('sha256',serialize($proof));
}

function avito_dispatch_settings(): string {
  return hash('sha256',serialize([avito_settings(),shop_source_selection(avito_settings())]));
}

/** A background change is not a reason to cancel an approved selection. On
 * invalidation check its actual inputs, including the selected price source. */
function avito_check_dispatch(array $review): void {
  avito_catalog_reset();
  avito_require_release();
  if (($review['until']??0)<time()) throw new AvitoBuildBusy('Время подтверждения истекло. Проверьте сохранённые товары ещё раз.');
  if (empty(setting_raw('avito_online')['hold']) || $review!==setting_raw('avito_selection_review')
      || $review['proof']['account']!==avito_selection_account() || $review['settings']!==avito_dispatch_settings())
    throw new AvitoBuildBusy('Изменились настройки кабинета Авито. Сверьте их и повторите отправку.');
  if (!avito_verified_file($review['hash'])) throw new AvitoBuildBusy('Изменился сам XML или срок действия документов. Проверьте выбранные товары.');
  $meta=setting_raw('avito_feed');
  if ($closed=$review['proof']['retired']??[]) {
    $bound=q_all('SELECT product_id,ad_id,avito_id,avito_status,in_feed FROM avito_items WHERE product_id IN ('.implode(',',array_map('intval',array_keys($closed))).')');
    if (count($bound)!==count($closed)) throw new AvitoStatusConflict();
    foreach ($bound as $row) {
      $record=$closed[$row['product_id']];
      if ($row['in_feed'] || $record[0]!==$row['ad_id'] || $record[1]!==(string)$row['avito_id']
          || $record[2]!==$row['avito_status']) throw new AvitoStatusConflict();
    }
  }
  $dirty=setting_raw('avito_feed_dirty');
  if (($meta['built_dirty']??-1)>=(float)$dirty) return;
  $expected=$review['chosen']??[];
  if (!$expected) throw new AvitoBuildBusy('Отсутствует список подтверждённых товаров.');
  $edit=avito_edit_options($review['proof']['patch']??'');
  $cat=avito_catalog(null,true,addToFeed:array_fill_keys(array_keys($expected),true),feedOnly:true,isolate:true);
  foreach ($expected as $pid=>$check) {
    $row=$cat[$pid]??null;
    if (!$row || !$row['in_feed'] || $row['item']['ad_id']!==avito_item_id((int)$pid)
        || hash('sha256',serialize($row['ad']))!==$check[0]
        || (string)$row['item']['avito_id']!==$check[1]
        || avito_binding_signature($row['p'])!==$check[2]
        || (isset($edit['price']) && avito_selection_price((int)$pid,$row,$edit['source'])!==$check[3]))
      throw new AvitoBuildBusy('Изменился выбранный товар «'.($row['p']['sku']??$pid).'». Сверьте его перед отправкой.');
  }
}

/** A missing listing is never evidence of a removal. Keep the chosen IDs
 * and let the owner reconcile the account without authorising a launch. */
final class AvitoStatusConflict extends AvitoBuildBusy {
  public function __construct(string $message='Статусы на сайте и в Авито различаются. Обновите их и проверьте выбор.') {
    parent::__construct($message);
  }
}

/** Read the relevant subset of the same v4 report. The upload identity is
 * pinned by avito_selection_proof before and after the entire comparison. */
function avito_closed_report(callable $api,array $keys): array {
  $result=[];
  foreach (array_chunk($keys,100) as $group) {
    $query=http_build_query(['query'=>implode(',',$group),'perPage'=>100,'page'=>1]);
    $page=$api('GET','/autoload/v4/uploads/current/items?'.$query,['timeout'=>20]);
    $meta=$page['meta']??[]; $items=$page['items']??null;
    if (($meta['page']??0)!==1 || ($meta['pages']??0)!==1 || ($meta['total']??0)!==count($group)
        || !is_array($items) || !array_is_list($items) || count($items)!==count($group))
      throw new AvitoStatusConflict('Авито вернул неполный список снятых объявлений. Обновите статусы.');
    try {avito_report_collect($items,$result,array_fill_keys($group,true));}
    catch (AvitoError $e) {throw new AvitoStatusConflict('Не совпали номера объявлений в отчёте Авито. Обновите статусы.');}
  }
  return $result;
}

/** Only an explicit stop corroborated by the catalogue, Core and the current
 * autoload report may be left out. A change to an active listing is never
 * part of this exception. Keep public IDs as decimal strings in the proof. */
function avito_synced_stops(array $sync,int $upload,string $account): array {
  $age=time()-($sync['stop_time']??0);
  if ($age<0 || $age>1800 || empty($sync['report_verified']) || !empty($sync['processing'])
      || ($sync['stop_upload']??null)!==$upload || ($sync['stop_account']??null)!==$account) return [];
  return $sync['stops']??[];
}

function avito_retired_rows(array $rows,array $selected,array $live,array $report,array $stops=[]): array {
  $result=$seen=[];
  foreach ($rows as $r) {
    $pid=(int)$r['product_id'];
    if (isset($selected[$pid])) continue;
    $key=$r['ad_id'];
    $id=(string)($r['avito_id']??'');
    if ($pid<1 || $key!==avito_item_id($pid) || !avito_selection_number($id) || isset($seen[$id]))
      throw new AvitoStatusConflict('Не удалось сопоставить номера объявлений. Обновите статусы.');
    $seen[$id]=true;
    $status=$live[$id]['status']??'';
    $local=$r['avito_status']??'';
    if ($status==='active' && $local==='active') continue;

    $entry=$report[$key]??[];
    $reported=$entry['avito_status']??'';
    $slug=$entry['section']['slug']??'';
    // A permanently deleted ad may disappear from Core. Only two
    // matching, explicit terminal decisions can justify its absence.
    $deleted=!isset($live[$id]) && $local==='removed' && $reported==='removed' && $slug==='removed_complete';
    // Permit a historical 'published' result only after two independent
    // Core reads confirm a later stop for this same account and listing.
    $later=$slug==='success_published' && $reported==='active' && $local===$status
      && in_array($status,['old','removed'],true) && ($stops[$key]??null)===[$id,$status];
    $archived=$local==='archived' && $reported==='archived' && $status==='removed';
    if (($entry['ad_id']??null)!==$key || (string)($entry['avito_id']??'')!==$id
        || (!$later && (
            (!$archived && !$deleted && ($local!==$status || $reported!==$status))
            || !in_array($reported,['old','archived','removed'],true)
            || !in_array($slug,['stopped_by_avito','removed_complete','removed_from_file'],true))))
      throw new AvitoStatusConflict('Список активных объявлений и отчёт Авито различаются. Обновите статусы.');
    $result[$pid]=[$key,$id,$local,$status,$reported,$slug];
  }
  return $result;
}

/** Some v4 reports also count IDs no longer present in the submitted file.
 * Require the exact archived XML plus a complete report and an audited
 * removal for every excess item. An arbitrary count mismatch is unsafe. */
function avito_closed_tail(array $items,array $ids,array $prior): array {
  $expected=array_fill_keys($ids,true);
  if (array_diff_key($expected,$items)) throw new AvitoStatusConflict('В отчёте Авито не хватает объявлений из файла. Обновите статусы.');
  $extra=array_diff_key($items,$expected);
  $tail=[];
  foreach ($extra as $key=>$it) {
    $pid=(int)substr($key,6);
    $id=(string)($it['avito_id']??'');
    if ($key!==avito_item_id($pid) || ($it['ad_id']??'')!==$key || !avito_selection_number($id)
        || ($prior[$pid][0]??null)!==$key || ($prior[$pid][1]??null)!==$id
        || !in_array($it['section']['slug']??'',['removed_from_file','removed_complete','stopped_by_avito'],true)
        || !in_array($it['avito_status']??'',['removed','archived','old'],true))
      throw new AvitoStatusConflict('В отчёте Авито есть другие объявления. Сверьте историю загрузок.');
    $tail[$pid]=$id;
  }
  ksort($tail);
  return $tail;
}

// A returned listing may have a new public ID while keeping the XML ID.
function avito_check_restored_keys(callable $api,array $live,array $retired,array $tail,array $report): void {
  if (!$retired && !$tail) return;
  foreach (avito_restored_ids($api,$live,$report) as $key=>$id) {
    $pid=(int)substr($key,6);
    if (isset($retired[$pid]) || isset($tail[$pid]))
      throw new AvitoStatusConflict('На Авито восстановили объявление с другим номером. Обновите статусы.');
  }
}

function avito_check_closed_core(array $proof,array $live): void {
  foreach ($proof['retired']??[] as $record) {
    if (($live[$record[1]]['status']??'')!==$record[3])
      throw new AvitoStatusConflict('Во время проверки изменился список снятых объявлений. Обновите статусы.');
  }
  foreach ($proof['closed_tail']??[] as $id) {
    if (isset($live[$id]) && !in_array($live[$id]['status']??'',['old','archived','removed'],true))
      throw new AvitoStatusConflict('На Авито восстановили объявление. Обновите статусы.');
  }
}

function avito_confirm_core(array $proof,callable $api): void {
  if (!isset($proof['core_ids'],$proof['core_seal']))
    throw new AvitoBuildBusy('Подготовьте объявления заново для сверки цен Авито.');
  if (!$proof['core_ids'] && empty($proof['retired']) && empty($proof['closed_tail'])) return;
  $progress=$GLOBALS['avito_progress']??null;
  if ($progress) $progress('Сверяем цены и названия с Авито перед отправкой');
  $live=avito_live_items($api);
  avito_check_closed_core($proof,$live);
  avito_check_restored_keys($api,$live,$proof['retired']??[],$proof['closed_tail']??[],[]);
  if (!hash_equals($proof['core_seal'],avito_core_seal($proof['core_ids'],$live)))
    throw new AvitoBuildBusy('На Авито изменилась цена или название. Проверьте актуальные данные перед отправкой.');
}

/** Re-read the same account's ID map inside the build snapshot. The current
 * product record (including supplier links and document flags) is deliberately
 * not an input for any unselected listing. */
function avito_frozen_ids(array $proof,array $links,array $original,array $selected): array {
  if (!hash_equals($proof['links']??'',hash('sha256',serialize($links))))
    throw new AvitoSelectionChanged('Обновились статусы Авито. Сверьте выбор ещё раз.');
  $ids=$seen=[];
  $closed=$proof['retired']??[];
  $active=array_fill_keys($proof['core_ids'],true);
  foreach ($links as $it) {
    $id=(int)$it['product_id'];
    $key=$it['ad_id'];
    if ($id<=0 || $key!==avito_item_id($id) || !isset($original[$key]) || isset($seen[$key]))
      throw new AvitoBuildBusy('Состав общего файла не совпадает с историей Авито. Обновите статусы.');
    $seen[$key]=true;
    if (isset($closed[$id])) {
      $record=$closed[$id];
      if (isset($selected[$id]) || isset($active[$it['avito_id']]) || $record[0]!==$key ||
          $record[1]!== (string)$it['avito_id'] || $record[2]!==$it['avito_status'] ||
          !in_array($record[2],['old','archived','removed'],true)) throw new AvitoStatusConflict();
      unset($closed[$id]);
      continue;
    }
    if (isset($selected[$id])) continue;
    if (!isset($active[$it['avito_id']])) throw new AvitoBuildBusy('Авито не подтвердил состав действующих объявлений. Обновите статусы.');
    $ids[$id]=$key;
  }
  if ($closed) throw new AvitoStatusConflict();
  if (array_diff_key($original,$seen)) throw new AvitoBuildBusy('Не удалось подтвердить состав общего файла.');
  return $ids;
}

/** Keep an existing ad exactly as last published, including explicit edits from
 * the verified table. A table correction is never a new catalogue approval. */
function avito_snapshot_fields(array $ad,array $sheet,array $live): array {
  if (array_diff_key($sheet,array_flip(['TNVED','OKPD2','NoDocuments','Price','Title','Description']))
      || array_diff_key($live,['Price'=>1,'Title'=>1]))
    throw new AvitoBuildBusy('Состав полей таблицы Авито изменился. Повторите сверку.');
  foreach (array_replace($sheet,$live) as $field=>$value) {
    if ($field==='NoDocuments' && $value===null) unset($ad[$field]);
    elseif (!is_string($value) || trim($value)==='') throw new AvitoBuildBusy('Не удалось прочитать значение в таблице Авито.');
    else $ad[$field]=$value;
  }
  return $ad;
}

/** Preview only. Confirmation must always read Core again; a cache hit
 * cannot produce a receipt and cannot open the publication window. */
function avito_preview_live(array $rows,array $pending): ?array {
  $snapshot=setting_raw('avito_live_prices');
  $sync=setting_raw('avito_sync');
  $age=time()-(int)($snapshot['at']??0);
  // A mismatched live check invalidates this snapshot for this operator only.
  if ((int)($snapshot['at']??0)<=(int)($_SESSION['av_live_changed_'.shop_id('avito')]??0)) return null;
  if ($age<0 || $age>300 || empty($sync['report_verified']) || !empty($sync['live_error']) ||
      !empty($sync['error']) || !empty($sync['processing']) || !empty($sync['report_error']) ||
      ($snapshot['account']??'')!==avito_selection_account()) return null;
  $drafts=array_fill_keys($pending,true);
  $live=[];
  foreach ($rows as $item) {
    if (isset($drafts[$item['ad_id']])) continue;
    $key=(string)$item['avito_id'];
    $price=avito_selection_number($snapshot['values'][$key]??null);
    $title=$snapshot['titles'][$key]??null;
    if (!$key || $item['avito_status']!=='active' || !$price || !is_string($title) || trim($title)==='') return null;
    if (preg_match('~[<>[:cntrl:]]~u',$title)) return null;
    $live[$key]=['status'=>'active','price'=>$price,'title'=>trim($title,' ')];
  }
  return $live;
}

function avito_selection_proof(array $chosen,?callable $api=null,?callable $archive=null,string $patch='',bool $manualReview=false,bool $newWb=false,?array &$receipt=null,bool $preview=false,bool $stopIfBusy=false): array {
  $receipt=null;
  $edit=avito_edit_options($patch);
  if (!$edit && !in_array($patch,['','description','description_live','codes','retry'],true)) throw new AvitoBuildBusy('Неизвестный режим обновления.');
  $api??='avito_api'; $archive??='avito_selection_archive';
  avito_require_release();
  $settings=avito_settings();
  if (empty(setting_raw('avito_online')['hold']) || $settings['mode']!=='selected' || $settings['enabled'] || !$chosen)
    throw new AvitoBuildBusy('Для разовой загрузки включите защиту общего файла и выберите ручной отбор без расписания сайта.');
  if ($stopIfBusy && ($delay=avito_upload_wait())) throw new AvitoUploadPending($delay);
  if (avito_selection_window()) throw new AvitoBuildBusy('Файл предыдущей отправки ещё доступен Авито. Дождитесь закрытия доступа.');
  avito_selection_unique_links($chosen);
  $u=avito_selection_latest($api);
  if ($stopIfBusy && $u['status']==='processing') throw new AvitoUploadPending(0);
  $s=avito_selection_source($api);
  $meta=setting_raw('avito_feed');
  $path=shop_av_path('avito-feed.xml');
  $ids=avito_report_feed_ids((int)($meta['count']??0));
  // A legacy save can already include an unsent selection. Only disregard
  // those records for the archive comparison if every one was chosen again.
  $pending=[];
  if ($ids && count($ids)>$u['stats']['count'] && $u['stats']['count']>0) {
    $waiting=avito_selection_pending();
    if (array_diff(array_column($waiting,'product_id'),$chosen))
      throw new AvitoBuildBusy('В файле есть другие товары без подтверждения. Сначала откройте «Проверить сохранённые» в разделе Авито.');
    $pending=array_column($waiting,'ad_id');
    $ids=array_values(array_diff($ids,$pending));
  }
  $tail=[];
  if ($ids && count($ids)<$u['stats']['count'] && !empty($meta['retired']) && $u['status']!=='processing'
      && $u['source']!=='OnlineTables' && $u['stats']['count']-count($ids)<=count($meta['retired'])) {
    $v4=avito_report_snapshot($api,'current');
    if (($v4['id']??null)!==$u['upload_id']) throw new AvitoStatusConflict();
    $tail=avito_closed_tail($v4['items'],$ids,$meta['retired']);
  }
  if (!$ids || count($ids)+count($tail)!==$u['stats']['count'] || !is_file($path)
      || !hash_equals($meta['checksum']??'',hash_file('sha256',$path)))
    throw new AvitoStatusConflict('Состав последней загрузки и файла сайта различается. Сверьте историю загрузок.');
  $table=$chosenTable=[];
  if ($archive==='avito_selection_archive' && $u['source']==='OnlineTables' && ($manualReview || $newWb) && $patch!=='retry') {
    $sheet=avito_online_read($u);
    $savedAds=array_map(static fn($a)=>$a['ad'],avito_previous_ads($path,$ids,[]));
    $different=avito_equivalent_rows($sheet,$savedAds);
    if ($different) {
      $targets=array_fill_keys(array_map('avito_item_id',$chosen),true);
      $verified=avito_table_preserve($sheet,$savedAds,$different,[]);
      $chosenTable=array_intersect_key($verified,$targets);
      $table=array_diff_key($verified,$targets);
      $different=[];
    }
    unset($sheet);
  } else $different=$archive($u,$path,$ids);
  if ($different) {
    $chosenDiff=array_intersect_key($different,array_fill_keys(array_map('avito_item_id',$chosen),true));
    if (!$chosenDiff) throw new AvitoBuildBusy('Последний файл Авито отличается от сохранённого. Сверьте его в разделе «Правки на Авито».');
    $first=array_key_first($chosenDiff);
    $sku=q_val('SELECT p.sku FROM avito_items a JOIN products p ON p.id=a.product_id WHERE a.ad_id=?',[$first]);
    $labels=['Title'=>'название','Price'=>'цена','Description'=>'описание','Images'=>'фото','Id'=>'состав файла',
      'TNVED'=>'ТН ВЭД','OKPD2'=>'ОКПД 2','EngineSparePartType'=>'тип детали двигателя','BodySparePartType'=>'тип детали кузова'];
    $fields=array_map(static fn($k)=>$labels[$k]??$k,array_slice($different[$first],0,4));
    throw new AvitoBuildBusy('В последней таблице Авито есть отличия от файла сайта. Расхождений по объявлениям — '.count($chosenDiff).'. Проверьте «'.($sku?:$first).'» ('.implode(', ',$fields).') в разделе «Правки на Авито». Важно сохранить эти изменения до отправки.');
  }
  $progress=$GLOBALS['avito_progress']??null;
  if ($progress) $progress('Проверяем активные объявления Авито');
  $rows=q_all('SELECT product_id,ad_id,avito_id,avito_status FROM avito_items WHERE in_feed=1 ORDER BY product_id');
  $cached=!$tail && $preview && $manualReview && !$newWb && $patch!=='retry' ? avito_preview_live($rows,$pending) : null;
  $live=$cached??avito_live_items($api);
  $coreAt=hrtime(true);
  $selected=array_fill_keys($chosen,true);
  if ($newWb && ($patch!=='' || $pending || array_intersect($chosen,array_column($rows,'product_id'))))
    throw new AvitoBuildBusy('В выборке новых товаров есть прежние или неподтверждённые объявления.');
  // A file must not re-open stopped ads just because other items were selected.
  $closedKeys=[];
  foreach ($rows as $item) {
    if (isset($selected[$item['product_id']])) continue;
    $public=(string)$item['avito_id'];
    if (($live[$public]['status']??null)==='active' && $item['avito_status']==='active') continue;
    if ($patch==='retry') throw new AvitoStatusConflict('Состав активных объявлений изменился. Для повтора нужен прежний состав.');
    $closedKeys[]=$item['ad_id'];
  }
  $report=avito_closed_report($api,$closedKeys);
  $stops=$closedKeys ? avito_synced_stops(setting_raw('avito_sync')?:[],$u['upload_id'],avito_selection_account()) : [];
  $retired=avito_retired_rows($rows,$selected,$live,$report,$stops);
  avito_check_closed_core(['retired'=>$retired,'closed_tail'=>$tail],$live);
  avito_check_restored_keys($api,$live,$retired,$tail,$report);
  $seen=$remote=$preserved=$coreIds=[];
  $fromCore=$edit || $patch==='description_live'||$patch==='retry';
  $savedAds??=array_map(static fn($r)=>$r['ad'],avito_previous_ads($path,array_column($rows,'ad_id'),[]));
  foreach ($rows as $row) {
    $id=(string)$row['avito_id'];
    if (isset($retired[$row['product_id']])) {
      unset($table[$row['ad_id']]);
      continue;
    }
    if (isset($selected[$row['product_id']]) && (!$patch || ($edit && in_array($row['ad_id'],$pending,true)))) continue;
    $outside=!isset($selected[$row['product_id']]);
    if (!$outside && $patch && (!$id || $row['avito_status']!=='active' || ($live[$id]['status']??'')!=='active'))
      throw new AvitoStatusConflict('Выбранное объявление сейчас не активно. Обновите статусы или уберите его из выбора.');
    if (!$id || isset($seen[$id]) || ($live[$id]['status']??'')!=='active')
      throw new AvitoStatusConflict();
    if ($fromCore || $outside || ($manualReview && $patch==='codes')) {
      $title=$live[$id]['title']??null;
      $price=avito_selection_number($live[$id]['price']??null);
      $prior=$savedAds[$row['ad_id']]??null;
      if (!$prior || !is_string($title) || trim($title)==='' || preg_match('~[<>[:cntrl:]]~u',$title)
          || mb_strlen($title)>AVITO_TITLE_MAX || !is_int($price) || $price<=0 || $price>10000000)
        throw new AvitoStatusConflict($outside
          ? 'Авито вернул неполные данные о ценах или названиях. Обновите статусы.'
          : 'Сверьте цену и название выбранного объявления №'.$id.' в Авито. Затем обновите статусы.');
      $title=trim($title,' ');
      $coreIds[]=$id;
      $fields=array_diff_assoc(['Price'=>(string)$price,'Title'=>$title],array_intersect_key($prior,['Price'=>1,'Title'=>1]));
      if (isset($chosenTable[$row['ad_id']])) {
        // The current Core value always takes precedence over a stale spreadsheet.
        unset($chosenTable[$row['ad_id']]['Price'],$chosenTable[$row['ad_id']]['Title']);
      }
      if (isset($table[$row['ad_id']])) {
        if (!$outside) throw new AvitoBuildBusy('Состав выбранных объявлений изменился.');
        // Price and title always come from Core via $preserved, and an
        // old spreadsheet price must never cause a spurious write.
        unset($table[$row['ad_id']]['Price'],$table[$row['ad_id']]['Title']);
        if (!$table[$row['ad_id']]) unset($table[$row['ad_id']]);
      }
      if ($fields && $outside) {
        if ((!$manualReview && !$newWb) || $patch==='retry')
          throw new AvitoBuildBusy('На Авито изменились цена или заголовок объявления №'.$id.'. Для сохранения правок выберите товары вручную и нажмите «Выгрузить на Авито».');
        // Owner review or the explicitly enabled new-WB job may preserve these fields.
        // All other fields outside the selection must still come from the archive.
        $preserved[$row['ad_id']]=$fields;
      } elseif ($fields) $remote[$row['ad_id']]=$fields;
    }
    $seen[$id]=true;
  }
  $limits=[];
  if ($patch==='retry') {
    if ($remote || $pending) throw new AvitoBuildBusy('Изменились цена, название или состав файла. Повтор остановлен.');
    $limits=avito_retry_proof($api,$u,$rows,$selected);
  }
  if (avito_selection_identity($u)!==avito_selection_identity(avito_selection_latest($api)))
    throw new AvitoStatusConflict('Во время проверки появилась другая загрузка. Обновите статусы.');
  if (!$edit && $patch && ($pending || array_diff($chosen,array_column($rows,'product_id'))))
    throw new AvitoBuildBusy('Оставьте в выборе только уже опубликованные товары из текущего XML.');
  $proof=['retired'=>$retired,'closed_tail'=>$tail,'chosen_table'=>$chosenTable,'table_fields'=>$table,'core_ids'=>$coreIds,'core_seal'=>avito_core_seal($coreIds,$live),
    'preserved'=>$preserved,'limits'=>$limits,'live_fields'=>$remote,'patch'=>$patch,'pending'=>$pending,'identity'=>avito_selection_identity($u),'hash'=>$meta['checksum'],'mode'=>$s['upload_mode'],
    'account'=>avito_selection_account(),'links'=>hash('sha256',serialize($rows))];
  if (!$preview) $receipt=['at'=>$coreAt,'request'=>$_SERVER['REQUEST_TIME_FLOAT']??null,'proof'=>hash('sha256',serialize($proof))];
  return $proof;
}

function avito_selection_account(): string {
  return hash('sha256',serialize([shop_id('avito'),avito_credentials(),avito_feed_url()]));
}

/** This parser is used only on validated, website-generated XML. Preserve
 * literal bytes between the Ad tags, not just a normalized field hash. */
function avito_selection_bytes(string $path,int $count): array {
  $xml=file_get_contents($path);
  $pos=0;
  while (($pos=strpos($xml,'<![CDATA[',$pos))!==false) {
    $end=strpos($xml,']]>',$pos);
    if ($end===false || preg_match('~</?Ad>~',substr($xml,$pos,$end-$pos)))
      throw new AvitoBuildBusy('Неоднозначное содержимое описания в файле.');
    $pos=$end+3;
  }
  $at=0;$blocks=[];
  while (($start=strpos($xml,'<Ad>',$at))!==false) {
    $end=strpos($xml,'</Ad>',$start);
    if ($end===false) throw new AvitoBuildBusy('Оборванная запись XML.');
    $at=$end+5;
    $raw=substr($xml,$start,$at-$start);
    if (!preg_match('~^<Ad>\s*<Id>(avtom-[1-9][0-9]*)</Id>~D',$raw,$m) || isset($blocks[$m[1]]))
      throw new AvitoBuildBusy('Не удалось проверить уникальность ID в общем XML.');
    $blocks[$m[1]]=$raw;
  }
  if (!$blocks || count($blocks)!==$count) throw new AvitoBuildBusy('Не все записи XML удалось сверить.');
  return $blocks;
}

// Start from the confirmed archive. Never pull an unrelated site edit into a partial update.
function avito_edit_code_tag(string $tag,string $kind): bool {
  if (!in_array($kind,['TNVED','OKPD2'],true)) return false;
  if (mp_regulatory_kind($tag)===$kind) return true;
  return (bool)preg_match($kind==='TNVED' ? '~(?:tn_?ved|tn_?code)$~iD' : '~okpd_?2$~iD',$tag);
}

function avito_selection_patch(string $mode,array $old,array $current,array $tags): array {
  if (($old['Id']??'')!==($current['Id']??null) || ($old['Category']??'')!==($current['Category']??null))
    throw new AvitoBuildBusy('Изменились ID или категория. Проверьте объявление целиком.');
  $edit=avito_edit_options($mode);
  if ($edit) {
    foreach ($current as $tag=>$value) {
      $group=avito_edit_group($tag);
      if (!isset($edit[$group]) || $group==='codes') continue;
      if ($value===null || $value==='' || $value===[]) continue;
      $old[$tag]=$value;
    }
    if (!isset($edit['codes']) || !$tags) return $old;
    $mode='codes';
  }
  if ($mode==='description' && trim($current['Description']??'')!=='') {
    $old['Description']=$current['Description'];
  } elseif ($mode==='codes' && $tags) {
    $found=false;
    foreach ($tags as $tag=>$kind) {
      // Some category schemas identify the classifier by its localized
      // label. Accept only an explicit classifier tag from that same schema.
      if (!avito_edit_code_tag($tag,$kind))
        throw new AvitoBuildBusy('Не удалось подтвердить поля кодов по схеме Авито.');
      if (!isset($current[$tag]) && !isset($old[$tag])) continue;
      if (avito_code_value($kind,(string)($current[$tag]??''))==='') throw new AvitoBuildBusy('Код отсутствует. Прежнее значение сохранено.');
      $old[$tag]=(string)$current[$tag]; $found=true;
    }
    if (!$found && !$edit) throw new AvitoBuildBusy('Нет подтверждённых кодов для отправки.');
  } else throw new AvitoBuildBusy('Недостаточно данных для частичного обновления.');
  return $old;
}

// Check the actual serialized result, independently of the field merge and XML writer.
function avito_verify_patch(array $before,array $after,string $mode,array $tags=[]): void {
  $edit=avito_edit_options($mode);
  foreach ($before+$after as $tag=>$_) {
    if (($before[$tag]??null)===($after[$tag]??null)) continue;
    if ((isset($edit['codes']) || $mode==='codes') && isset($tags[$tag]) && avito_edit_code_tag($tag,$tags[$tag])
        && avito_code_value($tags[$tag],(string)($after[$tag]??''))!=='') continue;
    if (isset($edit[avito_edit_group($tag)]) && !empty($after[$tag])) continue;
    if ($mode==='description' && $tag==='Description' && !empty($after[$tag])) continue;
    if ($mode==='codes' && in_array(mp_regulatory_kind($tag),['TNVED','OKPD2'],true) && !empty($after[$tag])) continue;
    throw new AvitoBuildBusy('При проверке изменилось лишнее поле «'.$tag.'». Отправка отменена.');
  }
}

function avito_selection_diff(array $old,array $new,array $ids): array {
  $chosen=array_fill_keys(array_map('avito_item_id',$ids),true);
  if (array_diff_key($old,$new) || array_diff_key($chosen,$new) || array_diff_key($new,$old+$chosen))
    throw new AvitoBuildBusy('Состав изменился вне выбора. Файл не заменён.');
  $delta=['added'=>0,'changed'=>0,'same'=>0,'outside'=>0];
  foreach ($new as $k=>$bytes) {
    if (!isset($chosen[$k])) {
      if ($old[$k]!==$bytes) throw new AvitoBuildBusy('Изменилось объявление вне выбора. Файл не заменён.');
      $delta['outside']++;
    } elseif (!isset($old[$k])) $delta['added']++;
    elseif ($old[$k]!==$bytes) $delta['changed']++;
    else $delta['same']++;
  }
  return $delta;
}

// A wait state grants no permission to send. Do not fetch a large archive
// or paginate Core until the current Avito job has actually finished.
final class AvitoUploadPending extends AvitoBuildBusy {
  public function __construct(public readonly int $seconds) {
    parent::__construct($seconds ? 'Пока действует ограничение Авито на частоту загрузок.' : 'Авито ещё обрабатывает предыдущую загрузку.');
  }
}

// Serialize separate writers with the launch request, then protect the exact
// bytes Avito is still allowed to fetch. Scope both locks to the same shop.
function avito_claim_edit() {
  $lock=fopen(shop_av_path('avito-upload.lock'),'c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
    if ($lock) fclose($lock);
    throw new AvitoBuildBusy('Другой запрос уже сохраняет или отправляет данные в Авито. Дождитесь его завершения.');
  }
  try {
    avito_catalog_reset();
    if (avito_selection_window()) {
      $until=date('H:i:s',setting_raw('avito_selection_window')['until']);
      throw new AvitoBuildBusy('Авито получает подтверждённый файл. Его можно изменить после '.$until.' мск.');
    }
    return $lock;
  } catch (Throwable $e) { fclose($lock); throw $e; }
}

/** A separate, short grant for one immutable version. Never unlock the
 * regular feed builder, profile settings or the scheduled upload queue. */
function avito_selection_window(): bool {
  $window=setting_raw('avito_selection_window');
  return !empty(setting_raw('avito_online')['hold']) && ($window['until']??0)>time()
    && ($window['hash']??'')===(setting_raw('avito_feed')['checksum']??null)
    && ($window['account']??'')===avito_selection_account();
}

/** Bind owner consent to this account, its current set of sources and its
 * feed URL. Adding another shop doesn't silently expand an opt-in. */
function avito_new_route(): string {
  $shops=shop_source_selection(avito_settings())??array_keys(shop_list('mp'));
  sort($shops);
  return hash('sha256',serialize([avito_selection_account(),$shops]));
}

function avito_new_consent(array $consent): bool {
  $s=avito_settings();
  return !empty($consent['since']) && $s['mode']==='selected' && !$s['enabled']
    && !empty(setting_raw('avito_online')['hold']) && ($consent['route']??'')===avito_new_route();
}

function avito_new_verified_ids(array $consent): array {
  if (!avito_new_consent($consent)) return [];
  $settings=avito_settings();
  $settings['new_wb_after']=$consent['since'];
  $candidates=avito_new_wb_candidates($settings);
  if (!$candidates) return [];
  $ids=[];
  foreach (array_chunk(array_keys($candidates),100) as $group) {
    $catalog=avito_catalog($group,true);
    foreach ($catalog as $id=>$row) {
      $item=$row['item'];
      if (!$row['p']['published'] || $row['base_reason']!=='' || $row['problems'] || $item['excluded'] || avito_has_history($item)) continue;
      $wb=avito_product_sources($row['p'])['wb']??null;
      if (!$wb || $candidates[$id]!==[(int)($wb['shop_id']??0),(string)($wb['external_id']??'')]) continue;
      $ids[$id]=$candidates[$id];
      if (count($ids)>=25) break 2;
    }
  }
  return $ids;
}

/** Standalone CLI entry only. A failure after local commit is never retried
 * automatically: the next run must first match an actual Avito archive. */
function avito_new_verified_job(?callable $api=null,?callable $archive=null): string {
  if (PHP_SAPI!=='cli' || cfg('avito_hold',false)) return '';
  $opt=setting_raw('avito_new_verified');
  if (!$opt) return '';
  if (!avito_new_consent($opt)) throw new AvitoBuildBusy('Состав магазинов, ключи или защита изменились. Включите новые товары заново.');
  if (avito_upload_wait() || avito_selection_window()) return 'cooldown';
  if (avito_status_review_needed()) return 'waiting for status review';
  $new=avito_new_verified_ids($opt);
  if (!$new) return 'no new items';
  avito_require_complete_import(true);
  $ids=array_keys($new);
  $proof=avito_selection_proof($ids,$api,$archive,newWb:true);
  if ($proof['identity'][3]==='processing') return 'waiting for previous upload';
  $args=['scope'=>'selected','proof'=>$proof,'ids'=>$ids,'protected'=>true,'only_new'=>$new,'consent'=>$opt];
  $review=avito_feed_build(false,$args+['intent'=>'review'],$api);
  if ($review['verified_delta']['added']!==count($ids)) throw new AvitoBuildBusy('Состав новых товаров изменился.');
  if ($proof!==avito_selection_proof($ids,$api,$archive,newWb:true,receipt:$receipt)) throw new AvitoBuildBusy('За время проверки кабинет изменился.');
  avito_upload('verified',null,$api,$args+['digest'=>$review['digest']],$receipt);
  return 'requested '.count($ids);
}

/** Only a new, reviewed selection can be undone. Do not hold a DB transaction
 * across Avito HTTP calls, or roll back edits made by someone else meanwhile. */
final class AvitoSelectionBackup {
  private string $previous='';
  private array $before=[];
  private array $ids=[];
  private string $seal='';

  private function state(): array {
    $rows=$this->ids ? q_all('SELECT test,in_feed,feed_hash,feed_price,feed_at,removed_at,product_id,ad_id
      FROM avito_items WHERE product_id IN ('.implode(',',$this->ids).') ORDER BY product_id') : [];
    $settings=[];
    foreach (['avito_feed','avito_feed_error','avito_auto_pending'] as $key)
      $settings[$key]=setting_raw($key);
    return [$settings,$rows,avito_selection_account()];
  }

  public function capture(array $ids): void {
    $this->ids=array_unique(array_map('intval',$ids));
    $this->before=$this->state();
    $this->previous=(string)tempnam(cfg('data_dir'),'av-prev-');
    if (!$this->previous || !copy(shop_av_path('avito-feed.xml'),$this->previous) ||
        hash_file('sha256',$this->previous)!==($this->before[0]['avito_feed']['checksum']??null))
      throw new AvitoBuildBusy('Не удалось проверить резервную копию XML. Рабочий файл не изменён.');
  }

  public function seal(): void {
    $this->seal=hash('sha256',serialize($this->state()));
  }

  public function rollbackFile(): void {
    if (!$this->previous || !rename($this->previous,shop_av_path('avito-feed.xml')))
      throw new RuntimeException('Не удалось вернуть прежний XML. Проверьте файл перед запуском.');
    $this->previous='';
  }

  public function restore(): bool {
    $lock=fopen(shop_av_path('avito-feed.lock'),'c');
    if (!$lock) return false;
    $candidate='';
    try {
      if (!avito_snapshot_lock($lock,LOCK_EX,hrtime(true)+1500000000)) return false;
      db()->beginTransaction();
      $GLOBALS['avtom_settings_cache']=[];
      $path=shop_av_path('avito-feed.xml');
      if (empty(setting_raw('avito_online')['hold']) || avito_selection_window()
          || $this->seal!==hash('sha256',serialize($this->state()))
          || hash_file('sha256',$path)!==setting_raw('avito_feed')['checksum']) return false;
      $candidate=(string)tempnam(cfg('data_dir'),'av-next-');
      if (!$candidate || !copy($path,$candidate)) return false;
      // Dirty is a monotonic invalidation watermark, not part of this
      // transaction's payload. Never roll back another worker's watermark.
      [$settings,$rows]=$this->before;
      foreach ($settings as $key=>$value) setting_save($key,$value);
      setting_save('avito_selection_review',null);
      setting_save('avito_selection_window',null);
      $upd=db()->prepare(shop_sql('UPDATE avito_items SET test=?,in_feed=?,feed_hash=?,feed_price=?,feed_at=?,removed_at=? WHERE product_id=? AND ad_id=?'));
      foreach ($rows as $row) $upd->execute(array_values($row));
      $this->rollbackFile();
      try { db()->commit(); }
      catch (Throwable $e) { rename($candidate,$path); throw $e; }
      return true;
    } finally {
      if (db()->inTransaction()) db()->rollBack();
      $GLOBALS['avtom_settings_cache']=[];
      if ($candidate && is_file($candidate)) @unlink($candidate);
      fclose($lock);
    }
  }

  public function __destruct() {
    if ($this->previous) @unlink($this->previous);
  }
}

/** A newer job alone is insufficient evidence after a lost response. */
function avito_selection_acknowledged(array $proof,array $feed,callable $api,?callable $archive=null): bool {
  try {
    $u=avito_selection_latest($api);
    if ($u['upload_id']<=$proof['identity'][0] || $u['source']!=='OpenAPI'
        || $u['stats']['count']!==$feed['count'] || $proof['account']!==avito_selection_account()) return false;
    $archive??='avito_archive_file';
    return $archive($u,static fn(string $file)=>[hash_file('sha256',$file)])===[$feed['checksum']];
  } catch (Throwable $e) { return false; }
}

class AvitoLaunchUnconfirmed extends DomainException {}
