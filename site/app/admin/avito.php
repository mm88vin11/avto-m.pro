<?php
/** Раздел «Авито»: объявления (цены, скидки, пробная партия, исключения, статусы), категории, настройки, история. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__.'/list-cache.php';
require_once APP_DIR.'/lib/avito_inbound.php';
$sub = $a[1] ?? '';
function av_bridge_owner(): string {
  return hash('sha256',serialize([admin_user()['id'],shop_id('avito'),avito_selection_account()]));
}
if ($sub==='bridge-session') {
  private_headers();
  if (!is_owner() || ($_SERVER['REQUEST_METHOD']??'')!=='GET') json_out(['ok'=>false],403);
  json_out(['ok'=>true,'csrf'=>csrf_token(),'shop_id'=>shop_id('avito'),'bridge_owner'=>av_bridge_owner()]);
}
$avitoHold = (bool)cfg('avito_hold', false);
$s = avito_settings();
$back = function (string $fallback = '/admin/avito') {
  $to = (string)($_POST['back'] ?? '');
  return strpos($to, '/admin/avito') === 0 && !preg_match('~[\r\n]~', $to) ? $to : $fallback;
};
$ajax = ($_SERVER['HTTP_X_AVITO'] ?? '') === '1';

/* ---------- общие части ---------- */
/** Restrict shortcuts to local, read-only destinations. A notification never
 * resends a request, grants consent or uses an API-supplied link. */
function av_notice(string $message,string $kind,bool $owner): string {
  $plain=h($message);
  if (!in_array($kind,['err','warn'],true)) return $plain;
  $target=match(true) {
    str_contains($message,'не подтвердил запуск'), str_contains($message,'принял запрос'),
    str_contains($message,'историю загрузок'), str_contains($message,'Историю загрузок') =>
      ['/admin/avito/history','История загрузок'],
    str_contains($message,'Правки на Авито') => ['/admin/avito#av-online','Сверить правки'],
    $owner && (str_contains($message,'ключи') || str_contains($message,'(403)')) =>
      ['/admin/avito/settings#av-keys','Проверить подключение'],
    str_contains($message,'Обновите статусы'),str_contains($message,'обновите статусы') =>
      ['/admin/avito#av-refresh','К обновлению статусов'],
    str_contains($message,'коды товара') => ['/admin/avito/codes','Открыть коды'],
    default=>null,
  };
  return $target ? $plain.' <a href="'.$target[0].'">'.$target[1].'</a>' : $plain;
}


function av_tabs(string $on): string {
  $tabs = ['' => 'Объявления', '/categories' => 'Категории', '/codes' => 'Коды товара', '/audit' => 'Проверка каталога', '/settings' => 'Настройки', '/history' => 'История загрузок'];
  if (!is_owner()) unset($tabs['/settings']);
  $o = '<nav class="a-tabs av-tabs" id="av-sections" aria-label="Разделы Авито">';
  foreach ($tabs as $p => $t) $o .= '<a href="/admin/avito' . $p . '"' . ($p === $on ? ' aria-current="page"' : '') . '>' . h($t) . '</a>';
  $notice = $on !== '' && cfg('avito_hold', false)
    ? '<div class="a-flash a-flash-warn" role="status" data-avito-hold-notice>'.a_icon('alert').'<span><strong>Выгрузка приостановлена.</strong> Сайт не выдаёт XML и не отправляет объявления. Уже опубликованные объявления остаются на Авито.</span></div>'
    : '';
  $toggle = static fn(string $label, string $id) => '<button hidden type="button" class="av-compact-toggle" aria-expanded="false" aria-controls="'.$id.'">'.$label.'<b></b>'.a_icon('chevron').'</button>';
  return '<div class="av-navigation">'
    .$toggle('Кабинет', 'av-cabinets').'<div id="av-cabinets">'.shop_panel('avito', isset($tabs[$on]) ? $on : '').'</div>'
    .$toggle('Раздел', 'av-sections').$o.'</nav></div>'.$notice;
}
function av_when(?string $at): string { return $at ? ru_date($at) : '—'; }
function av_pct($v): string { return rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }
function av_rub($n): string { return number_format(round((float)$n), 0, ',', ' ') . ' ₽'; }
function av_n(int $n, string $one, string $few, string $many): string { return $n . ' ' . plural($n, $one, $few, $many); }
/** Список по алфавиту (ё = е, без учёта регистра), ключи сохраняются */
function av_brand_filter($value): int|string {
  if ($value==='' || $value===0 || $value==='0') return 0;
  if (!is_string($value) && !is_int($value)) return -2;
  $parts=explode(',',(string)$value);
  $ids=[];
  foreach ($parts as $part) {
    // Invalid filters must never widen the selection, including mixed lists.
    if (!preg_match('~^(?:-1|[1-9][0-9]*)$~D',$part) || (string)(int)$part!==$part) return -2;
    $ids[(int)$part]=true;
  }
  ksort($ids,SORT_NUMERIC);
  return count($ids)===1 ? array_key_first($ids) : implode(',',array_keys($ids));
}
function av_selection_filters(string $back): array {
  parse_str((string)parse_url($back,PHP_URL_QUERY),$f);
  return ['category'=>(int)($f['cat']??0),'brand'=>av_brand_filter($f['brand']??0),
    'multiple'=>avito_multiple_filter($f['multiple']??''),
    'history'=>is_string($f['history']??'') ? ($f['history']??'') : 'invalid'];
}
function av_brand_label(int|string $brand): string {
  if (is_string($brand)) return implode(', ',array_map('av_brand_label',array_map('intval',explode(',',$brand))));
  return $brand===-1 ? 'Без бренда' : (brands_all(false)[$brand]['name']??'Бренд недоступен');
}
function av_alpha(array $rows, string $key = 'name'): array { return names_alpha($rows, $key); }
function av_attr_options(string $empty): array {
  $o = ['' => $empty];
  foreach (av_alpha(array_map(fn($a) => ['name' => attr_name($a), 'code' => $a['code']], attributes_all())) as $a) $o[$a['code']] = $a['name'];
  return $o;
}

/** Строка списка объявлений */
function av_row(array $row, array $cats, string $back): string {
  $p = $row['p']; $it = $row['item']; $pr = $row['price']; $st = $row['st'] ?? avito_status($row);
  $ph = $p['photos'][0] ?? null; $id = (int)$p['id'];
  $title = (string)($row['ad']['Title'] ?? avito_title($p,$it));
  $base = $pr['base'];
  ob_start(); ?>
  <li class="av-row" id="av-<?= $id ?>" data-id="<?= $id ?>" data-base="<?= $base !== null ? h(round($base, 2)) : '' ?>">
    <label class="av-sel"><input type="checkbox" form="av-bulk" name="ids[]" value="<?= $id ?>"><span class="a-sr-m">Выбрать <?= h($p['sku']) ?></span></label>
    <a class="av-img" href="/admin/avito/preview/<?= $id ?>" aria-label="Предпросмотр объявления <?= h($p['sku']) ?>"><?php if ($ph && ($src = img_url($ph, 400))): ?><img src="<?= h($src) ?>" alt="" loading="lazy" width="64" height="64"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
    <div class="av-main">
      <a class="av-name" href="/admin/avito/preview/<?= $id ?>" title="<?= h($p['name']) ?>"><?= h($title) ?></a>
      <p class="av-meta"><span class="av-sku"><?= h($p['sku']) ?></span><span><?= h(av_brand_label(avito_brand_id($p))) ?></span><span><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></span><?php if (!empty($row['oem_info']['original'])): ?><span>OEM: <?= h($row['oem_info']['original']) ?></span><?php endif; ?></p>
      <p class="av-tags" data-avito-tags><?php if (($row['doc_state'] ?? '') === 'ok'): ?><span class="av-tag">Подтверждение сохранено</span><?php endif; ?><?php if ($row['planned']??$row['in_feed']): ?><span class="av-tag">В следующий XML</span><?php elseif (!empty($it['in_feed'])): ?><span class="av-tag av-tag-off">Только в прошлом XML</span><?php endif; ?><?php if ((int)$it['excluded']): ?><span class="av-tag av-tag-off">Не выгружать</span><?php endif; ?><?php if ($it['discount'] !== null): ?><span class="av-tag av-tag-own">Своя скидка</span><?php endif; ?><?php if ($it['price_fixed']): ?><span class="av-tag av-tag-own">Своя цена</span><?php endif; ?></p>
    </div>
    <div class="av-st" data-avito-st>
      <p class="av-st-top"><a class="a-pill a-pill-<?= h($st['pill']) ?>" href="/admin/avito/preview/<?= $id ?>#av-issues" title="Проверка объявления <?= h($p['sku']) ?>"><?= h($st['label']) ?></a><?php if ($it['avito_status']==='active' && $it['avito_url'] && mp_link_ok($it['avito_url'],'avito')): ?> <a href="<?= h($it['avito_url']) ?>" target="_blank" rel="noopener">На Авито <?= a_icon('external') ?></a><?php endif; ?></p>
      <?php if (!$row['problems'] && $row['base_reason']==='' && in_array($st['k'], ['rejected', 'hidden'], true)): ?>
        <small class="av-row-ready">Текущий XML готов</small>
      <?php endif; ?>
      <?php if (is_owner() && ($flag=avito_multiple_label($it))!==''): ?>
        <a class="av-multiple-state" href="/admin/avito/preview/<?= $id ?>#av-stock"><?= h($flag) ?></a>
      <?php endif; ?>
      <small class="av-row-price"><?= $pr['price'] !== null ? h(av_rub($pr['price'])) : 'Цена не рассчитана' ?></small>
      <?php
        $why = $st['k'] === 'problem' ? ($row['problems'][0] ?? '') : $st['why'];
        $issues = array_values(array_unique(array_filter(array_merge([$why], $row['problems'], $row['warnings']))));
      ?>
      <?php if ($issues): ?>
        <a class="av-text-action" href="/admin/avito/preview/<?= $id ?>#av-issues">
          <span class="av-issue-summary"><?= h(mb_strimwidth($issues[0], 0, 125, '…')) ?></span>
          <span>Подробнее<?= count($issues) > 1 ? ' · ' . count($issues) : '' ?><span class="a-sr-m"> о товаре <?= h($p['sku']) ?></span></span>
        </a>
      <?php endif; ?>
    </div>
    <a class="a-btn a-btn-soft a-btn-sm av-edit-trigger" href="/admin/avito/preview/<?= $id ?>" data-avito-edit>Изменить</a>
    <dialog class="av-dialog" aria-labelledby="av-editor-title-<?= $id ?>">
      <header class="av-dialog-head">
        <h2 id="av-editor-title-<?= $id ?>">Объявление <?= h($p['sku']) ?></h2>
        <button type="button" class="a-btn a-btn-soft a-btn-sm" data-avito-close autofocus>Закрыть</button>
      </header>
      <form class="av-edit" method="post" action="/admin/avito/act" data-avito-row>
      <?= csrf_field() ?><input type="hidden" name="act" value="row"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= h($back . '#av-' . $id) ?>">
      <section class="av-inline-group" aria-label="Цена и скидка">
        <h3>Цена и скидка</h3>
        <div class="av-prices">
          <div class="av-pc"><span>Исходная цена</span><b data-avito-wb><?= $base !== null ? h(av_rub($base)) : '—' ?></b></div>
          <div class="av-pc av-pc-disc"><label for="avd-<?= $id ?>">Скидка, %</label>
            <div class="discount-step"><input id="avd-<?= $id ?>" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $it['discount'] !== null ? h(av_pct($it['discount'])) : '' ?>" placeholder="<?= h(av_pct($pr['inherited_discount'])) ?>" title="Пустое поле — скидка <?= h($pr['inherited_from']) ?>" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div>
          <div class="av-pc av-pc-total"><span>Цена на Авито</span><output data-avito-total><?= $pr['price'] !== null ? h(av_rub($pr['price'])) : '—' ?></output></div>
        </div>
        <p class="a-hint" data-avito-basis>
          <?php if ($base !== null): ?>
            <?= h($pr['base_from']) ?><?= $pr['wb'] !== null ? ' · ' . h($pr['wb_basis']) : '' ?>
          <?php else: ?>
            Нет цены для расчёта.<?php if (admin_can('marketplaces')): ?> Проверьте <a href="/admin/products/mp">обновление цен</a>.<?php endif; ?>
          <?php endif; ?>
        </p>
        <label class="av-inline-field">Своя цена, ₽<input name="price_fixed" inputmode="numeric" value="<?= $it['price_fixed'] ? (int)$it['price_fixed'] : '' ?>" placeholder="По правилам кабинета"></label>
        <small class="av-inline-hint">Пустая скидка — <?= h($pr['inherited_from']) ?>. Своя цена имеет приоритет.</small>
      </section>
      <section class="av-inline-group" aria-label="Название объявления">
        <h3>Объявление</h3>
        <label class="av-inline-field">Название на Авито · до 50 знаков<input name="title" maxlength="50" value="<?= h((string)$it['title']) ?>" placeholder="<?= h($row['default_title'] ?? avito_title($p, ['title' => null] + $it)) ?>"></label>
        <small class="av-inline-hint">Пустое поле — название из каталога.</small>
        <div class="av-row-links"><a class="a-btn a-btn-tone a-tone-sky a-btn-sm" href="/admin/avito/preview/<?= $id ?>">Предпросмотр</a><?php if (admin_can('products')): ?><a class="a-btn a-btn-tone a-tone-sky a-btn-sm" href="/admin/products/<?= $id ?>">Карточка товара</a><?php endif; ?></div>
        <div class="av-save-row"><button class="a-btn a-btn-tone a-tone-mint a-btn-sm" type="submit" data-avito-save>Сохранить объявление</button><small class="av-row-msg" role="status" aria-live="polite" data-avito-msg></small></div>
      </section>
      </form>
    </dialog>
  </li>
  <?php return (string)ob_get_clean();
}

function av_field_labels(array $p): array {
  $labels = ['Id' => 'Номер объявления', 'Title' => 'Название', 'Price' => 'Цена', 'Address' => 'Адрес', 'Category' => 'Категория', 'GoodsType' => 'Вид товара', 'ProductType' => 'Тип товара',
    'SparePartType' => 'Раздел', 'EngineSparePartType' => 'Тип детали двигателя', 'BodySparePartType' => 'Тип детали кузова', 'TransmissionSparePartType' => 'Тип детали трансмиссии',
    'Condition' => 'Состояние', 'AdType' => 'Вид объявления', 'Brand' => 'Производитель', 'OEM' => 'Номер детали OEM', 'Originality' => 'Оригинальность', 'TNVED' => 'ТН ВЭД', 'OKPD2' => 'ОКПД 2', 'Certificate'=>'Номер сертификата', 'Declaration'=>'Номер декларации', 'Availability' => 'Доступность', 'CountryExpedition' => 'Страна происхождения',
    'NDS' => 'НДС', 'ContactPhone' => 'Телефон', 'ManagerName' => 'Контактное лицо', 'ContactMethod' => 'Способ связи', 'ListingFee' => 'Оплата размещения',
    'WeightForDelivery' => 'Вес для доставки, кг', 'LengthForDelivery' => 'Длина, см', 'WidthForDelivery' => 'Ширина, см', 'HeightForDelivery' => 'Высота, см'];
  $rule=avito_cat_rules()[(int)$p['category_id']]??[];
  foreach(avito_schema_fields((string)($rule['leaf']??'')) as $field) if(!empty($field['tag'])&&!empty($field['label'])) $labels[$field['tag']]=$field['label'];
  $pvTags=avito_schema_number_tags(avito_schema_fields((string)($rule['leaf']??'')));
  if ($pvTags['number']) $labels[$pvTags['number']]='Номер · внутренний артикул';
  if ($pvTags['original']) $labels[$pvTags['original']]='Номер оригинала · OEM';
  $labels['NoDocuments']='Подтверждение о документах';
  return $labels;
}

/** Use a fresh one-time nonce for each step. Bind the selection and its baseline to the account. */
function av_open_review(array $batch,string $back): void {
  if (!empty($batch['chosen_prices'])) $batch['price_read']=avito_selection_price_snapshot($batch['ids']);
  try {
    $report=avito_feed_build(false,$batch+['intent'=>'review']);
  } catch (AvitoPartialSelection $e) {
    if (!$e->remaining || !isset($batch['proof']) || !is_owner() || ($batch['proof']['patch']??'')==='retry') throw $e;
    $batch['ids']=$e->remaining;
    $batch['picked_hash']=$e->readyHash;
    $batch['proof']=av_review_proof($batch['ids'],$batch['proof']['patch'],true);
    $report=avito_feed_build(false,$batch+['intent'=>'review']);
    $report['skipped']=count($e->issues);
    $report['problems']=$e->issues;
  }
  if ($batch['scope']==='picked') {
    $batch['ready_active']=$report['active_count']??0;
    $batch['ready_ids']=$report['ready_ids']??[];
    $batch['ready_hash']=$report['ready_hash']??null;
  }
  $delta=$report['verified_delta']??[];
  $requested=($delta['added']??0)+($delta['changed']??0)+($delta['retry']??0);
  $nonce=bin2hex(random_bytes(16));
  $_SESSION['av_xml_'.shop_id('avito')]=$batch+['uid'=>(int)admin_user()['id'],'nonce'=>$nonce,
    'until'=>time()+900,'version'=>APP_VERSION,'protected'=>!empty(setting_raw('avito_online')['hold']),'prior_count'=>max((int)($report['verified_delta']['changed']??0),(int)($report['prior']??0)-count($batch['proof']['pending']??[])),'requested'=>$requested,'digest'=>$report['digest'],'picked_hash'=>$report['picked_hash'],
    'ack'=>($batch['scope']!=='picked' && avito_configured()) || $batch['scope']==='prices' || !empty($report['other_changes']) || !empty($report['removed'])];
  av_review_xml($report,$back,$nonce);
}

// Restart only the preview. Never carry over the nonce, confirmation,
// proof or digest, and never expand the selection to a fresh filter result.
function av_recheck_picked(array $batch,string $patch,string $back): void {
  avito_catalog_reset();
  $params=array_intersect_key($batch,array_flip(['ids','category','brand','history','multiple']));
  av_open_review($params+['scope'=>'picked','rechecked'=>true,'restore_patch'=>$patch],$back);
}

// A waiting selection contains no proof, digest, consent or send action.
// Only the owner's exact IDs, filters and field choice survive a status refresh.
function av_wait_selection(array $params,string $patch,string $picked,string $back,AvitoUploadPending|AvitoError|AvitoStatusConflict $pending): void {
  $nonce=bin2hex(random_bytes(16));
  $until=time()+7200;
  $previous=$_SESSION['av_xml_'.shop_id('avito')]??[];
  $repeated=($previous['scope']??null)==='waiting' && ($previous['params']??null)===$params
    && ($previous['uid']??null)===(int)admin_user()['id'] && ($previous['account']??null)===avito_selection_account()
    && !empty($previous['refresh_statuses']) && $pending instanceof AvitoStatusConflict;
  $_SESSION['av_xml_'.shop_id('avito')]=[
    'scope'=>'waiting','uid'=>(int)admin_user()['id'],'version'=>APP_VERSION,'account'=>avito_selection_account(),
    'nonce'=>$nonce,'until'=>$until,'ids'=>$params['ids'],'params'=>$params,'patch'=>$patch,'picked_hash'=>$picked,
    'refresh_statuses'=>$pending instanceof AvitoStatusConflict
  ];
  $heading='Выбрано '.av_n(count($params['ids']),'товар','товара','товаров');
  $sync=$pending instanceof AvitoStatusConflict;
  $offline=$pending instanceof AvitoError;
  $button=$sync?'Обновить статусы':($offline?'Повторить проверку':'Проверить статус Авито');
  a_head($heading,'/avito'); ?>
  <section class="a-card av-feed-review" data-feed-review>
    <h1><?= h($heading) ?></h1>
    <p role="status"><?php if ($sync): ?><?= h($pending->getMessage()) ?>
      <?php elseif ($offline): ?><?= h($pending->getMessage()) ?>
      <?php elseif ($pending->seconds): ?>Следующая выгрузка доступна с <?= h(date('H:i:s',time()+$pending->seconds)) ?> мск.
      <?php else: ?>Авито ещё обрабатывает предыдущую загрузку.<?php endif; ?></p>
    <?php if ($repeated): ?><p>Если статусы снова не совпадут, передайте техническому специалисту снимок экрана и время проверки.</p><?php endif; ?>
    <p>Выбор сохранён. <?= $sync?'После обновления снова проверим эти товары.':'После проверки вы увидите список изменений.' ?> Без подтверждения ничего не отправится.</p>
    <form method="post" action="/admin/avito/act" class="av-btns">
      <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
      <button class="a-btn a-btn-primary" name="commit" value="check_ready"><?= h($button) ?></button>
      <?php if ($offline && in_array($pending->getCode(),[401,403],true) && is_owner()): ?>
        <a class="a-btn a-btn-ghost" href="/admin/avito/settings#av-keys" target="_blank" rel="noopener">Проверить подключение</a>
      <?php endif; ?>
      <?php if ($sync || $pending instanceof AvitoUploadPending): ?><a class="a-btn a-btn-ghost" href="/admin/avito/history" target="_blank" rel="noopener">История загрузок</a><?php endif; ?>
      <a class="a-btn a-btn-ghost" href="<?= h($back) ?>">К объявлениям</a>
    </form>
  </section>
  <?php a_foot();
}

// Convert only transient read failures into a retryable preview. Never
// wrap avito_upload here: the external POST may already have succeeded.
final class AvitoReviewUnavailable extends AvitoError {}
function av_review_proof(array $ids,string $patch,bool $preview,?array &$receipt=null): array {
  try {
    return avito_selection_proof($ids,patch:$patch,manualReview:true,receipt:$receipt,preview:$preview,stopIfBusy:true);
  } catch (AvitoError $e) {
    if ($e instanceof AvitoTokenError || $e instanceof AvitoIpDenied || in_array($e->getCode(),[401,403],true))
      throw new AvitoReviewUnavailable(avito_human_error($e),(int)$e->getCode(),$e);
    if ($e->getCode()===429) throw new AvitoReviewUnavailable('Авито ограничил частоту запросов. Повторите проверку позже.',0,$e);
    if ($e instanceof AvitoConnectionError || (!($e instanceof AvitoTokenError) && !($e instanceof AvitoIpDenied)
        && in_array($e->getCode(),[408,500,502,503,504],true))) {
      throw new AvitoReviewUnavailable('Авито не ответил вовремя. Через минуту нажмите «Повторить проверку».',0,$e);
    }
    throw $e;
  }
}

function av_prepare_selection(array $params,string $patch,string $picked,string $back,bool $ajax,?array $fresh=null): void {
  try {
    $proof=$fresh??av_review_proof($params['ids'],$patch,true);
    av_open_review($params+['scope'=>'selected','proof'=>$proof,'picked_hash'=>$picked,'fresh_review'=>$fresh!==null],$back);
  } catch (AvitoUploadPending|AvitoReviewUnavailable|AvitoStatusConflict $e) {
    if ($ajax) throw $e;
    av_wait_selection($params,$patch,$picked,$back,$e);
  } catch (AvitoSelectionChanged $e) {
    if ($ajax) throw $e;
    av_recheck_picked($params,$patch,$back);
  }
}

function av_review_skipped(array $report,bool $expanded=true): void {
  if (!$report['skipped']) return; ?>
  <details class="av-review-list av-review-issues"<?= $expanded?" open":"" ?>>
    <summary>Нужна проверка · <?= (int)$report['skipped'] ?></summary>
    <ul><?php foreach ($report['problems'] as $id=>[$sku,$why]): ?>
      <li><a href="/admin/avito/preview/<?= (int)$id ?>#av-issues" target="_blank" rel="noopener"><?= h($sku) ?></a><span><?= h($why) ?></span></li>
    <?php endforeach; ?></ul>
  </details>
<?php }

/** Отдельно показываем сохранение цен и названий, уже действующих на Авито. */
function av_review_live_fields(array $fields, bool $outside): void {
  if (!$fields) return;
  $products=[];
  foreach (array_chunk(array_keys($fields),400) as $keys) {
    $marks=implode(',',array_fill(0,count($keys),'?'));
    $products+=array_column(q_all("SELECT a.ad_id,p.sku FROM avito_items a JOIN products p ON p.id=a.product_id WHERE a.ad_id IN ($marks)",$keys),'sku','ad_id');
  } ?>
  <details class="av-review-list av-preserved"<?= $outside?' data-preserved-outside':'' ?>>
    <summary><?= $outside?'Сохраним правки из Авито · вне выбора':'Цены и названия из Авито · в выборе' ?> · <?= count($fields) ?></summary>
    <p><?= $outside?'Для этих объявлений сохраним актуальные цены и названия с Авито. В число выбранных изменений они не входят.':'У этих объявлений из выбора цены или названия на Авито отличаются от прежнего XML. Перенесём в файл значения с Авито.' ?></p>
    <ul><?php foreach ($fields as $adId=>$values): ?>
      <li><strong><?= h($products[$adId]??$adId) ?></strong><span><?= h(implode(' · ',array_filter([$values['Title']??null,isset($values['Price'])?av_rub($values['Price']):null],static fn($v)=>$v!==null))) ?></span></li>
    <?php endforeach; ?></ul>
  </details>
<?php }

function av_review_xml(array $report, string $back, string $nonce): void {
  $batch=$_SESSION['av_xml_'.shop_id('avito')];
  $scope=$batch['scope'];
  $picked=$scope==='picked';
  $restored=avito_edit_options($batch['restore_patch']??'');
  $shop=shop_list('avito')[shop_id('avito')];
  $brand=$batch['brand']??0;
  $category=$batch['category']??0;
  $categoryName=$category ? (categories_all(false)[$category]['name']??'') : '';
  $owner=is_owner();
  $configured=avito_configured();
  $canVerify=$picked && $owner && $configured && $batch['protected'] && avito_settings()['mode']==='selected' && !avito_settings()['enabled'];
  $heading=$picked ? ($canVerify?'Шаг 2 из 3 · Выбранные товары':'Только выбранные товары') : ($scope==='prices'?'Проверка цен Авито':'Общий XML Авито');
  if (!empty($batch['chosen_prices'])) $heading='Шаг 3 из 3 · Подтверждение цен';
  if (isset($batch['proof'])) $heading='Шаг 3 из 3 · Подтверждение отправки';
  a_head($heading, '/avito');
  ?>
  <section class="a-card av-feed-review" data-feed-review<?= $picked?' data-selection-only':'' ?>>
    <p class="av-crumbs"><a href="<?= h($back) ?>">Объявления</a> · <?= h($shop) ?><?= $picked && $categoryName!==''?' · '.h($categoryName):'' ?><?= $brand?' · Бренды «'.h(av_brand_label($brand)).'»':'' ?></p>
    <h1><?= $heading ?></h1>
    <?php if (!empty($batch['fresh_review'])): ?>
      <p role="status">Данные Авито изменились. Мы обновили расчёт для вашего выбора. Проверьте его перед отправкой.</p>
    <?php endif; ?>
    <?php if (!empty($batch['rechecked'])): ?>
      <p class="av-compare-summary" role="alert"><strong>Ничего не отправлено.</strong>
        <?= $picked?'Карточки или данные Авито изменились. Мы заново проверили выбранные товары. Сверьте список и поля обновления.':'Цены или состав объявлений изменились. Сверьте новые суммы перед подтверждением.' ?>
      </p>
    <?php endif; ?>
    <?php if (!empty($batch['chosen_prices'])):
      $diff=array_filter($report['price_plan'],static fn($v)=>$v['actual']!==null && $v['actual']!=$v['after'][0]);
      $fresh=count(array_column(array_filter($report['price_plan'],static fn($v)=>$v['actual']!==null),'sku'))===count($report['price_plan'])
        && (int)($report['price_at']??0)>=time()-900; ?>
      <p>Источник цены — <strong><?= h(avito_selection_price_labels()[$batch['price_source']??'wb']) ?></strong>. Слева текущая цена на Авито, справа новая. Описания, фото, общий файл и правила цен сайта не изменятся.</p>
      <ul class="av-review-list"><?php foreach ($report['price_plan'] as $v): ?><li><strong><?= h($v['sku']) ?></strong><span><?= $v['actual']===null?'Нет цены Авито':h(av_rub($v['actual'])) ?> → <?= h(av_rub($v['after'][0])) ?></span></li><?php endforeach; ?></ul>
      <?php if (!$fresh): ?><p>Обновите статусы и проверьте цены в течение 15 минут.</p>
      <?php elseif (!$diff): ?><p>Цены совпадают. Обновление не требуется.</p>
      <?php else: ?><form method="post" action="/admin/avito/act" class="av-btns">
        <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
        <label class="av-chk"><input type="checkbox" name="ack" value="1" required>Обновить только цены указанных объявлений</label>
        <button name="commit" value="direct" class="a-btn a-btn-primary" data-confirm="Передать только указанные цены по номерам объявлений?">Обновить цены · <?= count($diff) ?></button>
      </form><?php endif; ?>
      <a href="<?= h($back) ?>">К объявлениям</a>
      <?php av_review_skipped($report); ?>
    <?php elseif (isset($batch['proof'])):
      $delta=$report['verified_delta']; $count=$delta['added']+$delta['changed']+($delta['retry']??0);
      $processing=$batch['proof']['identity'][3]==='processing';
      $patch=$batch['proof']['patch']??'';
      $edit=avito_edit_options($patch);
      $wait=avito_upload_wait(); ?>
      <?php if (!empty($report['code_changes'])): ?>
        <details class="av-review-list" open>
          <summary>Актуальные коды из WB и Ozon · <?= count($report['code_changes']) ?></summary>
          <ul><?php foreach ($report['code_changes'] as $fields) foreach ($fields as $tag=>[$sku,$from,$to]): ?>
            <li><strong><?= h($sku) ?></strong> <?= $to===null?'Уберём устаревшую отметку «Документы не требуются»':h((['OKPD2'=>'ОКПД 2','TNVED'=>'ТН ВЭД'][$tag]??$tag).' · '.($from??'нет').' → '.$to) ?></li>
          <?php endforeach; ?></ul>
        </details>
      <?php endif; ?>
      <div class="av-compare-summary" data-verified-diff>
        <?php if (empty($delta['retry'])): ?>
          <p>Новых — <strong><?= $delta['added'] ?></strong> · к обновлению — <strong><?= $delta['changed'] ?></strong><?php if ($delta['same']): ?> · уже совпадают — <?= $delta['same'] ?><?php endif; ?>.</p>
        <?php else: ?>
          <p>Повтор после лимита правок · <strong><?= av_n($count,'объявление','объявления','объявлений') ?></strong>. Авито снова прочитает тот же файл.</p>
        <?php endif; ?>
        <?php if ($closedCount=count($batch['proof']['retired']??[])): ?>
          <p>Уже снято на Авито — <strong><?= $closedCount ?></strong>. Повторно их не отправим. Остальные активные объявления останутся в файле.</p>
        <?php else: ?><p>Остальные объявления останутся в файле без изменений со стороны сайта. Снятий нет.</p><?php endif; ?>
      </div>
      <?php if ($edit): ?>
        <p><strong><?= isset($edit['price'])?'Источник цены — '.h(avito_selection_price_labels()[$edit['source']]).'. ':'' ?></strong><?= $delta['added']?'Новые карточки передадим целиком. ':'' ?><?php if ($delta['changed'] || $delta['same']): ?>Выбранные поля — <?= h(implode(', ',array_intersect_key(avito_edit_fields(),$edit))) ?>. Пустые значения сохранят прежние данные.<?php endif; ?></p>
        <?php if ($report['edit_prices']): ?>
          <details class="av-review-list" open>
            <summary>Цены к отправке · <?= count($report['edit_prices']) ?></summary>
            <ul><?php foreach ($report['edit_prices'] as [$sku,$from,$to]): ?><li><strong><?= h($sku) ?></strong><span><?= $from===null?'Новый товар':h(av_rub($from)) ?> → <?= h(av_rub($to)) ?></span></li><?php endforeach; ?></ul>
          </details>
        <?php endif; ?>
      <?php elseif (in_array($patch,['description_live','codes'],true)): ?>
        <p><?= $patch==='codes'?'Обновим ТН ВЭД и ОКПД 2.':'Обновим описания.' ?> Цены и названия выбранных товаров возьмём из Авито.</p>
        <?php av_review_live_fields($batch['proof']['live_fields']??[],false); ?>
      <?php elseif ($patch==='description'): ?>
        <p>Обновим описания. Цены и названия выбранных товаров останутся как в прежнем XML. Они могут отличаться от значений на Авито.</p>
      <?php endif; ?>
      <?php if (!empty($report['skipped'])): ?>
        <p>Эти позиции пропустим. В отправку войдут только готовые изменения.</p>
        <?php av_review_skipped($report); ?>
      <?php endif; ?>
      <?php if (!empty($batch['proof']['chosen_table'])): ?>
        <p>У выбранных объявлений есть правки в таблице Авито. <?= $patch?'Сохраним их в полях, которые вы не меняете.':'При полной замене данные будут взяты с сайта.' ?></p>
      <?php endif; ?>
      <?php if (isset($edit['description']) || in_array($patch,['description','description_live'],true)):
        $samples=$report['description_samples']; $total=$report['description_count']; ?>
        <?php if ($samples): ?>
          <p><strong>Описания к отправке · <?= $total ?></strong><?= $total>count($samples)?' · показаны первые '.count($samples):'' ?></p>
          <?php foreach ($samples as $idx=>[$sku,$title,$text]): ?>
            <details class="av-review-list av-single" data-verified-description>
              <summary><?= h($sku) ?> · <?= h($title) ?></summary>
              <div class="av-single-field">
                <strong>Текст из XML</strong><span class="a-muted"><?= av_n(mb_strlen($text),'знак','знака','знаков') ?></span>
                <div tabindex="0"><?= h($text) ?></div>
              </div>
            </details>
          <?php endforeach; ?>
        <?php else: ?>
          <p>Описания совпадают с предыдущим XML.</p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($processing): ?>
        <p role="status">Ничего не отправлено. Авито ещё обрабатывает предыдущую загрузку. Откройте <a href="/admin/avito/history">историю загрузок</a>, нажмите «Обновить с Авито». Когда обработка завершится, выберите товары заново.</p>
      <?php elseif (!$count): ?><p role="status">Всё совпадает с прошлой выгрузкой. Отправлять повторно не нужно.</p>
      <?php elseif ($wait): ?><p role="status">Ничего не отправлено. Авито ограничивает частоту загрузок. Через <?= (int)ceil($wait/60) ?> мин. выберите товары заново.</p>
      <?php else: ?>
        <p><strong>На Авито отправим изменения по выбранным товарам. Авито читает общий файл.</strong> Если вы редактировали текст только в кабинете Авито, проверьте, что он попал в последнюю таблицу. Отдельные правки в редакторе могут быть недоступны через API.</p>
        <?php if ($batch['proof']['identity'][1]==='OnlineTables' || $batch['proof']['mode']==='manual'): ?>
          <details class="av-file-info a-muted">
            <summary>Как Авито прочитает файл</summary>
            <?php if ($batch['proof']['identity'][1]==='OnlineTables'): ?><p>Онлайн-таблица сверена с сайтом. Формат изменится с XLSX на XML.</p><?php endif; ?>
            <?php if ($batch['proof']['mode']==='manual'): ?><p>В Авито включён ручной режим. Если запуск с сайта недоступен, выберите в Авито загрузку по ссылке.</p><?php endif; ?>
          </details>
        <?php endif; ?>
        <form method="post" action="/admin/avito/act" class="av-verify-actions">
          <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
          <label class="av-chk av-review-confirm"><input required type="checkbox" name="ack" value="1">Разрешаю Авито получить этот файл в течение 10 минут. Согласен с возможной оплатой размещения.</label>
          <?php if ($batch['prior_count']): ?>
            <label class="av-chk av-review-confirm"><input required type="checkbox" name="ack_prior" value="1">Разрешаю повторно передать ранее выгруженные товары из выбора (<?= (int)$batch['prior_count'] ?>). Понимаю, что ручные правки на Авито могут быть потеряны.</label>
            <?php if (empty($batch['proof']['patch'])): ?><p class="a-muted">Чтобы добавить только новые объявления, вернитесь к списку и выберите «Выгрузка → Новые для Авито».</p><?php endif; ?>
          <?php endif; ?>
          <button class="a-btn a-btn-primary" name="commit" value="send_verified" data-av-count="<?= $count ?>">Отправить на Авито · <?= $count ?></button>
          <a href="<?= h($back) ?>" class="a-btn a-btn-ghost">Отмена</a>
        </form>
      <?php endif; ?>
      <?php if ($processing || !$count || $wait): ?><a href="<?= h($back) ?>">К объявлениям</a><?php endif; ?>
    <?php elseif ($picked):
      $n=(int)$report['count'];
      $canPick=$n && avito_settings()['mode']!=='all';
      $activeCount=$report['active_count']??0;
      $page=$report['page']??1; ?>
      <div class="av-compare-summary">
        <p><strong>Готово <span data-feed-total><?= $n ?></span> из <?= count($batch['ids']) ?></strong><?php if ($activeCount): ?> · уже на Авито — <?= $activeCount ?><?php endif; ?>.</p>
        <?php if (!$n): ?><p>Пока нечего отправлять. Откройте артикул ниже, исправьте данные и выберите товары заново.</p>
        <?php elseif ($canVerify): ?>
          <p><?php if ($report['skipped']): ?>Позиции без обязательных данных пропустим. Остальные можно отправить сейчас. <?php endif; ?>На следующем шаге вы увидите, что изменится. Без подтверждения ничего не отправится.</p>
        <?php elseif (!$owner): ?><p>Отправку с сайта подтверждает владелец. Вы можете раскрыть артикул и скопировать поля вручную.</p>
        <?php elseif (!$configured): ?><p>Для отправки с сайта <a href="/admin/avito/settings#av-profile">подключите кабинет Авито</a>. Пока можно скопировать поля вручную.</p>
        <?php elseif (!$canPick || avito_settings()['enabled']): ?><p>Для отправки только выбранных товаров установите режим «Только выбранные товары» и выключите расписание в <a href="/admin/avito/settings#av-upload">настройках Автопубликации</a>.</p>
        <?php else: ?><p>Для выборочной отправки включите <a href="/admin/avito#av-online">защиту от перезаписи</a> в «Правках на Авито». Для работы со всем файлом откройте «Файлы и проверка».</p>
        <?php endif; ?>
      </div>
      <?php av_review_skipped($report,true); ?>
      <?php if (!empty($report['notices'])): ?>
        <details class="av-review-list">
          <summary>Можно отправить с замечаниями · <?= count($report['notices']) ?></summary>
          <ul><?php foreach ($report['notices'] as $pid=>[$sku,$why]): ?>
            <li><a href="/admin/avito/preview/<?= (int)$pid ?>#av-issues" target="_blank" rel="noopener"><?= h($sku) ?></a><span><?= h($why) ?></span></li>
          <?php endforeach; ?></ul>
        </details>
      <?php endif; ?>
      <?php if ($n): ?>
        <?php if ($owner && $configured && ($canVerify || $activeCount)): ?>
          <div class="av-verify-actions">
            <?php if ($canVerify):
              $limited=$activeCount===$n && ($batch['history']??'')==='limited'; ?>
              <fieldset class="av-field-picker" data-av-edit data-active="<?= $activeCount ?>" data-total="<?= $n ?>">
                <legend><?= $activeCount?'Что обновить на Авито':'Какую цену указать' ?></legend>
                <?php if ($activeCount): ?>
                  <?php if ($activeCount<$n): ?><p>Новые карточки отправим целиком. Для <?= $activeCount ?> активных объявлений обновим только отмеченные поля.</p><?php endif; ?>
                  <div class="av-pick-tools">
                    <label class="av-chk"><input type="checkbox" data-pick-all>Выбрать все поля</label>
                    <span class="a-muted" data-pick-count></span>
                  </div>
                  <div class="av-patch-fields">
                    <?php foreach (avito_edit_fields() as $field=>$label): ?>
                      <label class="av-chk"><input type="checkbox" name="fields[]" value="<?= h($field) ?>" form="av-merge"<?= isset($restored[$field])?' checked':'' ?>><?= h($label) ?></label>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <label class="av-price-choice a-field"><span>Источник цены</span>
                  <select class="a-input" form="av-merge" name="price_source">
                    <?php if (!$activeCount): ?><option value="">По настройкам Авито</option><?php endif; ?>
                    <?php foreach (avito_selection_price_labels() as $key=>$label): ?>
                      <option value="<?= h($key) ?>"<?= ($restored['source']??'')===$key?' selected':'' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <?php if ($activeCount): ?>
                  <label class="av-edit-mode a-field"><span>Режим обновления</span>
                    <select form="av-merge" name="edit_mode" class="a-input">
                      <option value="fields">Отмеченные поля</option>
                      <option value="full">Карточка целиком по настройкам сайта</option>
                      <?php if ($limited): ?><option value="retry" selected>Повторить после лимита без изменений</option><?php endif; ?>
                    </select>
                  </label>
                <?php endif; ?>
                <p class="a-muted" role="status" data-pick-note><?= $activeCount?'Отметьте нужные поля. Остальные значения возьмём из предыдущей выгрузки, актуальные цены и названия сверим с Авито.':'В объявление попадёт полная карточка. На следующем шаге проверьте изменения.' ?></p>
              </fieldset>
              <button form="av-merge" class="a-btn a-btn-primary" name="commit" value="verify_selection" data-av-count="<?= $n ?>">Перейти к отправке · <?= $n ?></button>
            <?php elseif ($activeCount): ?>
              <label class="av-price-choice a-field">Источник цены
                <select name="price_source" form="av-merge" class="a-input"><?php foreach (avito_selection_price_labels() as $key=>$label): ?><option value="<?= h($key) ?>"><?= h($label) ?></option><?php endforeach; ?></select>
              </label>
              <button form="av-merge" class="a-btn a-btn-primary" name="commit" value="selection_prices">Проверить цены активных объявлений</button>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <p>Ниже — данные карточек сайта. Итоговые изменения проверьте на следующем шаге.</p>
        <?php foreach ($report['cards'] as $pid=>$card):
          [$sku,$title]=$report['ready'][$pid];
          $item=$card['item']; $ad=$card['ad'];
          $active=($item['avito_status']??'')==='active';
          $url=$active?mp_avito_status_url($item['avito_id']??null,$item['avito_url']??null):null;
          $known=$active || avito_has_history($item);
          $liveTitle=avito_live_title($item);
          $labels=av_field_labels($card)+['Description'=>'Описание','CompatibleCars'=>'Совместимость','Delivery'=>'Доставка'];
          $fields=['Description','Title','Price'];
          $more=array_diff(array_keys($ad),[...$fields,'Images','Id','ListingFee']);
          ?>
          <details class="av-review-list av-single" data-individual-card="<?= (int)$pid ?>"<?= !$canVerify && $pid===array_key_first($report['cards'])?' open':'' ?>>
            <summary><?= h($sku) ?> · <?= h($title) ?></summary>
            <div class="av-btns">
              <a class="a-btn a-btn-soft" target="_blank" rel="noopener noreferrer" href="<?= h($url ?: ($known?'https://www.avito.ru/profile':'https://www.avito.ru/additem')) ?>"><?= $url?'Открыть объявление':($known?'Мои объявления':'Открыть Авито') ?></a>
              <a href="/admin/avito/preview/<?= (int)$pid ?>" target="_blank" rel="noopener">Предпросмотр</a>
            </div>
            <p class="a-muted"><?= $url?'Войдите в кабинет продавца и измените только нужные поля.':($known?'Товар уже сохранялся. Перед ручным размещением проверьте его статус в кабинете.':'Перед размещением проверьте, нет ли уже такого товара в кабинете Авито.') ?></p>
            <?php if ($liveTitle!==null && $liveTitle!==$title): ?><p class="a-hint">Сейчас на Авито «<?= h($liveTitle) ?>». Название в карточке сайта отличается. Проверьте, какой вариант сохранится в выбранном режиме.</p><?php endif; ?>
            <?php foreach ([$fields,$more] as $idx=>$keys): ?>
              <?php if ($idx): ?><details><summary>Характеристики, коды и фото</summary><?php endif; ?>
              <?php foreach ($keys as $tag):
                $value=$ad[$tag]??'';
                if (is_array($value)) {
                  $parts=[]; array_walk_recursive($value,static function($v) use (&$parts) { $parts[]=(string)$v; });
                  $value=implode(', ',$parts);
                }
                if ($value==='') continue;
                $value=(string)$value; $label=$labels[$tag]??$tag; ?>
                <div class="av-single-field">
                  <strong><?= h($label) ?></strong>
                  <button type="button" class="a-btn a-btn-ghost a-btn-sm" aria-label="Скопировать поле «<?= h($label) ?>»" data-copy="<?= h($value) ?>" data-copy-msg="Скопировано">Скопировать</button>
                  <div tabindex="0"><?= h($value) ?></div>
                </div>
              <?php endforeach; ?>
              <?php if ($idx): ?>
                <div class="av-btns"><?php foreach (($ad['Images']??[]) as $k=>$photo): ?><a href="<?= h($photo) ?>" download target="_blank" rel="noopener">Фото <?= $k+1 ?></a><?php endforeach; ?></div>
              </details><?php endif; ?>
            <?php endforeach; ?>
          </details>
        <?php endforeach; ?>
        <?php if ($n>10): ?>
          <form method="post" action="/admin/avito/act" class="av-btns">
            <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>"><input type="hidden" name="commit" value="page">
            <?php if ($page>1): ?><button class="a-btn a-btn-soft" name="individual_page" value="<?= $page-1 ?>">Назад</button><?php endif; ?>
            <span><?= 10*($page-1)+1 ?>–<?= min(10*$page,$n) ?> из <?= $n ?></span>
            <?php if ($page*10<$n): ?><button class="a-btn a-btn-soft" name="individual_page" value="<?= $page+1 ?>">Далее</button><?php endif; ?>
          </form>
        <?php endif; ?>
      <?php endif; ?>
      <form id="av-merge" method="post" action="/admin/avito/act">
        <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
        <a href="<?= h($back) ?>" class="a-btn a-btn-ghost">К списку</a>
        <?php if ($n): ?>
          <details class="av-file-options">
            <summary>Файлы и проверка</summary>
            <p class="a-muted">Скачивание ничего не отправит. Не заменяйте основной файл частичной копией, иначе Авито может снять остальные объявления.</p>
            <?php if ($canPick): ?>
              <label class="av-chk"><input type="checkbox" name="refresh_others" value="1">При проверке общего XML также пересчитать остальные товары по данным сайта</label>
            <?php endif; ?>
            <div class="av-btns">
              <button name="download" value="1" class="a-btn a-btn-ghost">Скачать XML выбранных</button>
              <?php if ($canPick): ?><button name="commit" value="combine" class="a-btn a-btn-soft" data-review-combined>Проверить общий файл</button><?php endif; ?>
            </div>
          </details>
        <?php endif; ?>
      </form>
    <?php else:
      $wait=avito_upload_wait();
      $sections=['added'=>'Новые в общем файле','changed'=>'Обновятся с прежним ID','removed'=>'Уйдут из файла','retained'=>'Сохранят прежнюю версию']; ?>
      <p>В общем файле <strong data-feed-total><?= av_n($report['count'],'объявление','объявления','объявлений') ?></strong>. Активны по данным Авито — <strong data-xml-count="active"><?= $report['active'] ?></strong>. Файл ещё не изменён.</p>
      <?php if ($scope==='selected'): ?>
        <?php if (avito_settings()['existing_policy']==='automatic'): ?><p class="a-muted">Включено автообновление прежних записей. При следующей фоновой сборке изменения вне выбора тоже попадут в XML. <a href="/admin/avito/settings#av-upload">Настройки</a></p><?php endif; ?>
        <p>Из выбранных — <b><?= $report['selected'] ?></b> из <?= count($batch['ids']) ?>. Других объявлений в файле — <b data-xml-count="outside"><?= $report['outside'] ?></b>, с изменениями — <b><?= (int)$report['other_changes'] ?></b>.</p>
      <?php endif; ?>
      <p>Без изменений в XML — <strong data-xml-count="unchanged"><?= (int)$report['unchanged'] ?></strong>.<?php if ($report['preserved']): ?> Из них с отложенными правками сайта — <?= (int)$report['preserved'] ?>.<?php endif; ?></p>
      <p>Авито перечитает все объявления из общего файла при следующей загрузке. Даже записи без изменений в XML могут заменить ручные правки в кабинете.</p>
      <?php if ($scope==='prices'): ?>
        <p><b><?= !empty($batch['undo'])?'Отмена последней операции':'Цена WB'.($batch['percent']?' с поправкой '.h($batch['percent']).'%':' без скидки Авито') ?></b> · проверено <?= count($batch['ids']) ?> · подходят <?= count($report['price_plan']) ?> · пропущено <?= (int)$report['skipped'] ?>.</p>
        <p class="a-muted">Слева цена прошлого XML, справа новая сумма. Состав файла, названия, описания и фото не меняются.</p>
        <?php $knownPrices=array_filter($report['price_plan'],static fn($r)=>$r['actual']!==null);
          $priceDiffs=array_filter($knownPrices,static fn($r)=>$r['actual']!=$r['after'][0]); ?>
        <p>Цены Авито<?php if ($knownPrices): ?> на <?= h(date('d.m H:i',(int)setting_raw('avito_live_prices')['at'])) ?> · известны <?= count($knownPrices) ?> · отличаются от новых <?= count($priceDiffs) ?><?php else: ?> пока неизвестны<?php endif; ?>. Для свежих данных нажмите «Обновить статусы» и повторите проверку.</p>
        <details class="av-review-list" data-price-plan open><summary>Цены до и после</summary>
          <ul><?php foreach ($report['price_plan'] as $pid=>$item): ?>
            <li><a href="/admin/avito/preview/<?= (int)$pid ?>" target="_blank" rel="noopener"><?= h($item['sku']) ?></a><span><?= h(av_rub($item['before'][0])) ?> → <b><?= h(av_rub($item['after'][0])) ?></b>
              <?php if ($item['actual']!==null): ?> · Авито <b><?= h(av_rub($item['actual'])) ?></b><?php endif; ?>
              <?php if ($item['quote']): ?> · WB <?= h(number_format($item['quote'][0],2,',',' ')) ?> ₽ от <?= h(date('d.m H:i',$item['quote'][1])) ?> · <?= $item['after'][1]===null?'по цене WB':'фиксированная цена' ?><?php endif; ?>
            </span></li>
          <?php endforeach; ?></ul>
        </details>
      <?php endif; ?>
      <dl class="av-feed-diff">
      <?php foreach ($sections as $key=>$text): if (!$report[$key] && $key==='retained') continue; ?>
        <div><dt><?= h($text) ?></dt><dd><strong data-xml-count="<?= $key ?>"><?= $report[$key] ?></strong>
        <?php foreach ($report['samples'][$key] as $pid=>$sku): if ($sku===null): ?><span>Удалённый товар № <?= (int)$pid ?></span><?php continue; endif; ?>
          <a href="/admin/avito/preview/<?= (int)$pid ?>" target="_blank" rel="noopener"><?= h($sku) ?></a>
        <?php endforeach; if ($report[$key]>10): ?> <span class="a-muted">и ещё <?= $report[$key]-10 ?></span><?php endif; ?></dd></div>
      <?php endforeach; ?>
      </dl>
      <?php if ($report['removed']):
        $inactive=$report['inactive']??['archived'=>0,'removed'=>0];
        $known=array_sum($inactive);
        $lastSync=setting_raw('avito_sync')?:[];
        $recent=$known && avito_configured() && !empty($lastSync['report_verified']) && !avito_status_review_needed();
        if ($known): ?>
          <p data-xml-inactive>По последней сверке среди исключаемых записей в архиве — <b><?= $inactive['archived'] ?></b>, удалено — <b><?= $inactive['removed'] ?></b>. Эти записи останутся в истории.</p>
        <?php endif; ?>
        <?php if (!$recent || $known!==$report['removed']): ?><p class="a-flash a-flash-warn">Авито может снять с публикации объявления, которые уйдут из файла.</p><?php endif; ?>
      <?php endif; ?>
      <?php if (!$batch['protected']): ?>
      <p>«Сохранить XML» заменит файл по ссылке. Если включено расписание Авито, площадка заберёт его автоматически. При запуске возможны списания за размещение.</p>
      <?php if ($wait): ?><p class="a-hint">Следующий запуск через <?= (int)ceil($wait/60) ?> мин. Сохранить файл можно сейчас.</p>
      <?php elseif (!avito_configured()): ?><p class="a-hint">Для запуска с сайта подключите API Авито. Файл можно скачать или сохранить по ссылке.</p><?php endif; ?>
      <?php endif; ?>
      <form method="post" action="/admin/avito/act" class="av-btns">
        <?= csrf_field() ?><input type="hidden" name="act" value="apply_xml"><input type="hidden" name="nonce" value="<?= h($nonce) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
        <?php if ($batch['ack']): ?><label class="av-chk av-review-confirm"><input type="checkbox" name="ack" value="1" required>Подтверждаю изменения общего файла<?= $report['other_changes']?' вне моего выбора ('.$report['other_changes'].')':'' ?><?= $report['removed']?' и исключение '.av_n($report['removed'],'позиции','позиций','позиций'):'' ?>.</label><?php endif; ?>
        <?php if ($scope==='prices' && is_owner() && avito_configured() && $priceDiffs && count($knownPrices)===count($report['price_plan']) && (int)setting_raw('avito_live_prices')['at']>=time()-900): ?>
          <button name="commit" value="direct" class="a-btn a-btn-primary" data-confirm="Сохранить XML и сразу передать только цены в <?= count($priceDiffs) ?> активных объявлениях? Автозагрузка всего профиля не запустится.">Сохранить XML и передать только цены · <?= count($priceDiffs) ?></button>
        <?php endif; ?>
        <?php if (empty(setting_raw('avito_online')['hold'])): ?>
          <button name="commit" value="save" class="a-btn a-btn-soft">Сохранить XML</button>
        <?php else: ?>
          <?php if (is_owner()): ?><button name="commit" value="save" class="a-btn a-btn-soft">Сохранить XML только на сайте</button><?php endif; ?>
          <p>По расписанию этот файл не отправляется. Владелец может разрешить его передачу в разделе <a href="/admin/avito#av-online">«Правки на Авито»</a>.</p><?php endif; ?>
        <?php if (!$wait && avito_configured() && empty(setting_raw('avito_online')['hold'])): ?><button name="commit" value="send" class="a-btn a-btn-primary" data-confirm="Запустить обработку общего файла из <?= $report['count'] ?> объявлений и других источников профиля? Возможны расходы.">Сохранить и отправить на Авито</button><?php endif; ?>
        <button name="download" value="1" formnovalidate class="a-btn a-btn-ghost">Скачать общий XML</button>
        <a href="<?= h($back) ?>" class="a-btn a-btn-ghost">Отмена</a>
      </form>
      <?php av_review_skipped($report); ?>
    <?php endif; ?>
  </section>
  <?php a_foot();
}

function av_xml_output($stream,bool $download,bool $picked=false): never {
  while (ob_get_level()) ob_end_clean();
  private_headers();
  header('Content-Type: '.($download?'application/xml':'text/plain').'; charset=utf-8');
  if ($download) header('Content-Disposition: attachment; filename="'.($picked?'avito-selected':'avito-avto-m').'.xml"');
  fpassthru($stream);
  fclose($stream);
  exit;
}

/* ================= действия ================= */
if ($sub === 'act') {
  if (!a_require_post()) redirect('/admin/avito');
  $act = (!empty($_POST['publish_selected']) || !empty($_POST['publish_catalog'])) ? 'publish' : (string)($_POST['act'] ?? '');
  $msg = ''; $kind = 'ok';
  try {
    // Guard before changing the schedule, selection or profile, including direct POSTs.
    if (in_array($act, ['auto_enable','publish','upload','rebuild','apply_xml','manual_connect','connect'], true)) avito_require_release();
    if (in_array($act, ['bulk','publish'],true) && isset($_POST['selection'])) {
      $raw = (string)$_POST['selection'];
      if ($raw !== '' && !preg_match('~^[1-9][0-9]*(?:,[1-9][0-9]*)*+$~D',$raw)) throw new DomainException('Некорректный список товаров.');
      if ($raw !== '' || !isset($_POST['ids'])) $_POST['ids'] = $raw === '' ? [] : explode(',', $raw);
      $_POST['scope'] = !empty($_POST['publish_catalog']) ? 'all' : 'selected';
    }
    switch ($act) {
      case 'stock_group':
        if (!$ajax || !is_owner() || !is_string($_POST['action']??null))
          throw new DomainException('Остатки меняет владелец кабинета.');
        $groupList=static function()use($back) {
          $href=$back();
          parse_str((string)parse_url($href,PHP_URL_QUERY),$args);
          foreach($args as $v) if(!is_string($v)) throw new DomainException('Повторите выбор товаров.');
          $params=av_selection_filters($href);
          $query=['q'=>mb_substr(trim($args['q']??''),0,100),'st'=>$args['st']??'',
            'cat'=>$params['category'],'brand'=>$params['brand'],'multiple'=>$params['multiple'],
            'history'=>$params['history'],'sort'=>''];
          return [admin_avito_page($query,1)[6],$params];
        };
        json_out(['ok'=>true]+avito_group_stock($_POST['action'],$_POST,'avito_api',$groupList));
        break;
      case 'multiple_check':
        if (!$ajax || !is_owner() || !is_array($_POST['ids']??null)) throw new DomainException('Откройте раздел Авито под учётной записью владельца.');
        json_out(['ok'=>true]+avito_multiple_recheck($_POST['ids'],'avito_api'));
        break;
      case 'new_verified':
        if (!is_owner()) throw new DomainException('Автопубликацией управляет владелец кабинета.');
        if (!empty($_POST['stop_new'])) {
          setting_save('avito_new_verified',null);
          $msg='Автопубликация новых товаров выключена. Уже принятые Авито задания не отменяются.';
          break;
        }
        avito_require_release();
        if (($_POST['allow_new']??'')!=='new_wb' || setting_raw('avito_new_verified') || !avito_configured())
          throw new DomainException('Проверьте настройки и согласие на автопубликацию.');
        $opt=['since'=>time(),'route'=>avito_new_route(),'user'=>(int)admin_user()['id']];
        if (!avito_new_consent($opt)) throw new DomainException('Выберите ручной отбор без расписания сайта и включите защиту общего файла.');
        $source=avito_selection_source('avito_api');
        setting_save('avito_new_verified',$opt);setting_save('avito_new_last',null);
        $msg='Включена проверка новых товаров WB раз в час. '.$source['message'];
        break;
      case 'bridge_check':
      case 'bridge_import':
        if (!$ajax || !is_owner()) throw new DomainException('Войдите в кабинет владельца.');
        $id=(string)($_POST['avito_id']??'');
        $attached=avito_inbound_check($id);
        $key='avito_bridge_'.shop_id('avito').'_'.(int)$attached['product_id'];
        $signature=hash('sha256',serialize([$attached,avito_selection_account(),admin_user()['id']]));
        if ($act==='bridge_check') {
          $_SESSION[$key]=['expires'=>time()+25,'sig'=>$signature];
          json_out(['ok'=>true,'msg'=>'Объявление найдено.','url'=>mp_avito_status_url($id,$attached['avito_url']??null)]);
        }
        $grant=$_SESSION[$key]??[];unset($_SESSION[$key]);
        if (($grant['expires']??0)<time() || ($grant['sig']??null)!==$signature)
          throw new DomainException('Повторите проверку связи с объявлением.');
        $r=avito_inbound_import([['avito_id'=>$id,'url'=>(string)($_POST['url']??''),'description'=>(string)($_POST['description']??'')]],'browser');
        if ($r['skipped']) throw new DomainException('Не удалось прочитать описание целиком.');
        $msg=$r['pending']?'Текст сохранён для сверки. Проверьте карточку в админке.':($r['accepted']?'Описание принято в админку.':'Текст уже сохранён.');
        json_out(['ok'=>true,'msg'=>$msg,'pid'=>(int)$attached['product_id']]);
        break;
      case 'owner_export':
        if (!is_owner()) throw new DomainException('Нужны права владельца.');
        $upload=$_FILES['listings']??[];
        if (($upload['error']??1)!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']))
          throw new DomainException('Не удалось получить файл. Выберите XLSX до 16 МБ.');
        require_once APP_DIR.'/lib/avito_owner_export.php';
        $r=avito_inbound_import(avito_owner_export($upload['tmp_name']),'xlsx');
        $msg='Принято — '.$r['accepted'].', без изменений — '.$r['unchanged'].', на проверку — '.$r['pending'].', пропущено — '.$r['skipped'].'. Публикация не запускалась.';
        if($r['skipped']||$r['pending'])$kind='warn';
        break;
      case 'online_hold':
      case 'online_review':
      case 'online_accept':
        if (!is_owner()) throw new DomainException('Сверку подтверждает владелец.');
        if ($act==='online_hold') $holdGuard=avito_claim_edit();
        $state=(array)setting_raw('avito_online');
        if ($act==='online_hold') {
          $state['hold']=!empty($_POST['hold']);
          if (!$state['hold']) {
            $latest=avito_online_latest();
            if ($latest && (int)($state['upload']??0)<$latest['upload_id'])
              throw new DomainException('Сначала сверьте загрузку Авито. Защита сохранена.');
          }
          if (!$state['hold'] && ($_POST['checked']??'')!=='full_profile') throw new DomainException('Сначала проверьте изменения в объявлениях.');
          setting_save('avito_new_verified',null);
          setting_save('avito_selection_window',null);
          setting_save('avito_selection_review',null);
          setting_save('avito_online',$state);
          avito_touch();
          $msg=$state['hold']?'Защита включена. Сайт не отдаёт файл по ссылке.':'Защита снята. Выпуск по расписанию снова доступен.';
          break;
        }
        $u=avito_online_latest();
        if (!$u || (int)($state['upload']??0)>=$u['upload_id']) {
          $msg='Новых ручных загрузок в последних 50 запусках нет. Правки в самом объявлении нужно сверить вручную.';
          break;
        }
        $source=avito_verify_source();
        if ($source['state']!=='verified'||!empty($source['other_feeds'])) throw new DomainException('Подтвердите единственный источник в настройках Авито.');
        $rows=avito_online_read($u);
        $pending='online_review_'.shop_id('avito');
        if ($act==='online_accept') {
          $confirm=$_SESSION[$pending]??[];
          unset($_SESSION[$pending]);
          if (empty($_POST['checked']) || ($confirm['uid']??0)!==(int)admin_user()['id'] || $confirm['until']<time()
              || !hash_equals($confirm['nonce'],(string)($_POST['nonce']??'')))
            throw new DomainException('Повторите сверку и подтвердите перенос кодов.');
          $result=avito_online_apply($rows,$u['upload_id'],$confirm['digest']);
          $msg='Таблица сверена. Исправлено записей в XML — '.$result['count'].'. Запуск Авито не запрашивался.';
          break;
        }
        $plan=avito_online_plan($rows,$u['upload_id']);
        $nonce=bin2hex(random_bytes(16));
        $_SESSION[$pending]=['uid'=>(int)admin_user()['id'],'nonce'=>$nonce,'digest'=>$plan['digest'],'until'=>time()+900];
        a_head('Правки на Авито','/avito'); ?>
        <section class="a-card av-feed-review">
          <h1>Правки на Авито</h1>
          <p>В таблице <?= count($rows) ?> объявлений. Изменения кодов или документов — <?= count($plan['change']) ?>. Файл сайта ещё не изменён.</p>
          <?php foreach ($plan['groups'] as $text=>$n): ?><p><?= h($text) ?> · <?= (int)$n ?> шт.</p><?php endforeach; ?>
          <?php if ($plan['omit']): ?><p class="a-flash a-flash-warn">В таблице оставлено только подтверждение «Документы не нужны» без номера сертификата. В карточке сайта сертификат сохранится. Сверьте товары перед переносом.</p>
          <?php foreach ($plan['omit'] as $id=>$_): ?><a href="/admin/avito/preview/<?= (int)$id ?>" target="_blank" rel="noopener">Товар № <?= (int)$id ?></a><?php endforeach; endif; ?>
          <?php if ($plan['issues']): ?>
            <p>Есть другие отличия. В «Правках на Авито» включите защиту, перенесите изменения в карточки, затем выберите их и откройте «Выгрузить на Авито» → «Файлы и проверка» → «Проверить общий файл». Проверьте состав и нажмите «Сохранить XML только на сайте». Повторите сверку до снятия защиты.</p>
            <?php foreach ($plan['issues'] as $id=>$labels): ?><a target="_blank" rel="noopener" href="/admin/avito/preview/<?= (int)$id ?>">№ <?= (int)$id ?> · <?= h(implode(', ',$labels)) ?></a><?php endforeach; ?>
          <?php else: ?>
            <form method="post" class="av-btns" action="/admin/avito/act">
              <?= csrf_field() ?><input type="hidden" name="act" value="online_accept"><input type="hidden" name="nonce" value="<?= h($nonce) ?>">
              <label class="av-chk av-review-confirm"><input type="checkbox" name="checked" required value="1">Сверил правки и документы. Учитывать эту таблицу в XML. Авито сможет прочитать файл по расписанию.</label>
              <button class="a-btn a-btn-primary"><?= $plan['change']?'Принять коды':'Подтвердить совпадение' ?></button>
            </form>
          <?php endif; ?>
          <a href="/admin/avito">Вернуться к объявлениям</a>
        </section>
        <?php a_foot();return;
      case 'description_override': {
        if (!is_owner()) throw new DomainException('Изменять описание Авито может только владелец.');
        $id = (int)($_POST['id'] ?? 0);
        $reset = isset($_POST['restore_auto']);
        $text = $reset ? null : (string)($_POST['description_text'] ?? '');
        try {
          avito_description_save($id, (string)($_POST['revision'] ?? ''), $text);
        } catch (DomainException $e) {
          if ($text !== null && strlen($text) <= AVITO_DESC_MAX * 4 && mb_check_encoding($text, 'UTF-8'))
            $_SESSION['av_description_draft'] = [shop_id('avito'), $id, $text];
          throw $e;
        }
        unset($_SESSION['av_description_draft']);
        $msg = ($reset ? 'Включено автоматическое описание.' : 'Своё описание сохранено.')
          .' Для отправки отметьте товар в списке Авито и выберите обновление объявления.';
        break;
      }
      case 'row': {
        $id = (int)($_POST['id'] ?? 0);
        if (!q_val('SELECT id FROM products WHERE id=?', [$id])) throw new DomainException('Товар не найден — обновите страницу.');
        $cur = avito_items([$id])[$id];
        $disc = avito_discount_value($_POST['discount'] ?? '');
        $fixed = trim(num_clean((string)($_POST['price_fixed'] ?? '')));
        if ($fixed !== '' && (!ctype_digit($fixed) || (int)$fixed < 1 || (int)$fixed > 10000000)) throw new DomainException('Своя цена — целое число рублей.');
        $title = trim(preg_replace('~\s+~u', ' ', (string)($_POST['title'] ?? '')));
        if (mb_strlen($title) > AVITO_TITLE_MAX) throw new DomainException('Название на Авито — до 50 знаков.');
        q('UPDATE avito_items SET discount=?, price_fixed=?, title=? WHERE product_id=?', [$disc, $fixed === '' ? null : (int)$fixed, $title === '' ? null : $title, $cur['product_id']]);
        $msg = 'Сохранено.';
        avito_touch();
        if ($ajax) {
          $cat = admin_avito_list();
          json_out(['ok' => true, 'msg' => $msg, 'ready' => !$cat[$id]['problems'] && empty($cat[$id]['item']['excluded']) && $cat[$id]['base_reason']==='', 'html' => base_filter(av_row($cat[$id], categories_all(false), (string)preg_replace('~#.*$~', '', $back())))]);
        }
        break;
      }
      case 'bulk': {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (($_POST['scope'] ?? '') === 'all') throw new DomainException('Для массового изменения цен или снятия выберите отмеченные товары или все по фильтру.');
        if (($_POST['scope'] ?? '') === 'filter') $ids = array_map('intval', explode(',', (string)($_POST['filter_ids'] ?? '')));
        $ids = array_values(array_unique(array_filter($ids)));
        $filters=av_selection_filters($back());
        $op = (string)($_POST['op'] ?? '');
        if ($op==='wb_price') {
          if (!$ids) throw new DomainException('Отметьте товары для проверки цен.');
          av_open_review(['scope'=>'prices','ids'=>$ids]+$filters+avito_price_batch_options($_POST),$back());
          return;
        }
        if ($op === 'document_confirm') {
          if (!is_owner() || ($_POST['scope'] ?? '') !== 'selected' || ($_POST['document_attestation'] ?? '') !== '1') {
            throw new DomainException('Владелец должен отметить конкретные товары и подтвердить, что остальные документы не требуются.');
          }
          $expected = json_decode((string)($_POST['doc_snapshot'] ?? ''),true);
          if (!is_array($expected) || !$expected || array_diff(array_keys($expected), $ids)) {
            throw new DomainException('Обновите список и выберите товары для подтверждения.');
          }
          $n = avito_save_documents_confirmation(array_keys($expected), (int)admin_user()['id'], true, $expected,$filters);
          $_SESSION['av_restore_'.shop_id('avito')] = implode(',', $ids);
          $msg = 'Подтверждение сохранено для '.$n.' из '.count($ids).' выбранных. Чтобы обновить объявления сейчас, отправьте их на Авито.';
          break;
        }
        if (!$ids) throw new DomainException('Отметьте товары галочками или выберите «Все по фильтру».');
        avito_items($ids);
        $in = implode(',', $ids); $n = count($ids);
        if ($op==='exclude' || $op==='include') {
          $include=$op==='include';
          $accepted=avito_change_selection($ids,$include,$filters);
          $msg=($include?'Разрешено для следующей проверки — ':'Исключено из плана — ').$accepted.'. Последний файл и публикации пока не изменены.';
          if (!$include && $accepted && !empty(setting_raw('avito_online')['hold']))
            $msg.=' Для снятия откройте объявление в Авито. После снятия нажмите «Обновить статусы».';
          if ($include && $accepted) {
            $_SESSION['av_restore_'.shop_id('avito')] = implode(',',array_column(q_all("SELECT product_id FROM avito_items WHERE excluded=0 AND test=1 AND product_id IN ($in) AND COALESCE(avito_status,'') NOT IN ('removed','blocked','unknown')"),'product_id'));
            $msg.=' Нажмите «Выгрузить на Авито», чтобы увидеть результат.';
          }
          if ($accepted<$n) {
            $kind='warn';
            $msg.=' Пропущено — '.($n-$accepted).'. Проверьте удалённые и заблокированные объявления в кабинете Авито, затем обновите статусы.';
          }
          break;
        }
        db()->beginTransaction();
        try {
          avito_check_bulk_filters($ids,$filters);
          switch ($op) {
            case 'discount':
              $d = avito_discount_value($_POST['discount'] ?? '');
              if ($d === null) throw new DomainException('Укажите скидку.');
              q("UPDATE avito_items SET discount=? WHERE product_id IN ($in)", [$d]);
              $msg = 'Скидка ' . av_pct($d) . ' % задана для ' . $n . ' ' . plural($n, 'товара', 'товаров', 'товаров') . '.';
              break;
            case 'discount_reset': q("UPDATE avito_items SET discount=NULL WHERE product_id IN ($in)"); $msg = 'Своя скидка снята — действует скидка категории или общая.'; break;
            case 'price_reset': q("UPDATE avito_items SET price_fixed=NULL, title=NULL WHERE product_id IN ($in)"); $msg = 'Своя цена и название сброшены. Цена рассчитывается по правилам кабинета.'; break;
            default: throw new DomainException('Выберите действие.');
          }
          avito_touch();
          db()->commit();
        } catch (Throwable $e) {
          if (db()->inTransaction()) db()->rollBack();
          throw $e;
        }
        break;
      }
      case 'price_step':
        if (!$ajax || !is_owner() || !avito_configured() ||
            ($_SESSION['av_direct_'.shop_id('avito')]['account']??'')!==hash('sha256',serialize(avito_credentials())))
          throw new DomainException('Проверьте кабинет и войдите как владелец.');
        json_out(avito_price_direct_step((string)($_POST['token']??''),(int)admin_user()['id'],'avito_api'));
        break;
      case 'wb_prices':
        $options=avito_price_batch_options($_POST);
        $ids=$options['undo'] ? array_keys(setting_raw('avito_price_undo')['rows']??[])
          : array_column(q_all('SELECT product_id FROM avito_items WHERE in_feed=1 ORDER BY product_id'),'product_id');
        if (!$ids) throw new DomainException('В этом кабинете нет цен для обновления.');
        av_open_review(['scope'=>'prices','ids'=>$ids]+$options,$back());
        return;
      case 'publish':
      case 'upload':
      case 'rebuild':
        $scope=$act==='publish' ? (($_POST['scope']??'')==='all' ? 'all':'picked') : 'current';
        $ids=($_POST['scope']??'')==='filter' ? explode(',',(string)($_POST['filter_ids']??'')) : (array)($_POST['ids']??[]);
        $ids=$scope==='picked' ? array_values(array_unique(array_map('intval',$ids))) : [];
        $filters=$scope==='picked' ? av_selection_filters($back()) : [];
        av_open_review(compact('scope','ids')+$filters,$back());
        return;
      case 'apply_xml':
        $key='av_xml_'.shop_id('avito');
        $batch=$_SESSION[$key]??null;
        $intent=isset($_POST['download'])?'download':($_POST['commit']??'');
        $lastKey='av_sent_'.shop_id('avito');
        $last=$_SESSION[$lastKey]??null;
        if ($intent==='send_verified' && $last && is_owner() && $last['uid']===(int)admin_user()['id']
            && $last['until']>=time() && hash_equals($last['nonce'],(string)($_POST['nonce']??''))
            && $last['account']===avito_selection_account()) {
          $kind=$last['kind'];
          $msg=$kind==='ok'?'Авито уже принял этот запрос. Повторной отправки не было.':'Запрос уже сделан. Проверьте результат в истории загрузок. Повторной отправки не было.';
          break;
        }
        if (!$batch || ($batch['version']??'')!==APP_VERSION || $batch['uid']!==(int)admin_user()['id'] || $batch['until']<time() ||
            !hash_equals($batch['nonce'],(string)($_POST['nonce']??'')) || !in_array($intent,['download','save','send','combine','direct','page','send_verified','verify_selection','selection_prices','check_ready'],true)) {
          throw new DomainException('Проверка устарела или уже использована. Проверьте состав XML ещё раз.');
        }
        if ($intent==='check_ready' || $batch['scope']==='waiting') {
          if ($intent!=='check_ready' || $batch['scope']!=='waiting' || !is_owner() || !avito_configured()
              || $batch['account']!==avito_selection_account()) throw new DomainException('Откройте выбранные товары в нужном кабинете.');
          // Only a server-issued wait screen can request status sync. It
          // has no publication proof or consent, even on repeated clicks.
          if (!empty($batch['refresh_statuses'])) {
            $sync=avito_sync_statuses();
            avito_catalog_reset();
            if ($batch['account']!==avito_selection_account()) throw new DomainException('Кабинет сменился. Заново выберите товары.');
            if (!empty($sync['error']) || !empty($sync['live_error']) || !empty($sync['report_error'])) {
              $problem=new AvitoStatusConflict('Статусы обновились не полностью. Повторите проверку через минуту.');
              if ($ajax) throw $problem;
              av_wait_selection($batch['params'],$batch['patch'],$batch['picked_hash'],$back(),$problem);
              return;
            }
          }
          av_prepare_selection($batch['params'],$batch['patch'],$batch['picked_hash'],$back(),$ajax);
          return;
        }
        if (isset($batch['proof'])) {
          if (!is_owner() || $intent!=='send_verified' || $batch['scope']!=='selected' || empty($batch['protected'])
              || ($_POST['ack']??'')!=='1' || $batch['proof']['identity'][3]==='processing'
              || ($batch['prior_count']>0 && ($_POST['ack_prior']??'')!=='1')
              || empty($batch['requested']) || !avito_configured()) throw new DomainException('Перед запуском проверьте выбор и условия отправки.');
          unset($_SESSION[$key]);
          $confirmedSelection=true;
          $params=array_intersect_key($batch,array_flip(['ids','category','brand','history','multiple']));
          $patch=$batch['proof']['patch']??'';
          try {
            $proof=av_review_proof($batch['ids'],$patch,false,$receipt);
            if ($proof!==$batch['proof']) {
              $_SESSION['av_live_changed_'.shop_id('avito')]=time();
              // Never carry paid consent into a recalculated review. Reuse
              // only the fresh GET result when the account and IDs still match.
              $fixed=array_flip(['hash','identity','mode','account','links','patch','pending','retired','closed_tail']);
              if ($ajax || array_intersect_key($proof,$fixed)!==array_intersect_key($batch['proof'],$fixed))
                throw new AvitoSelectionChanged('Данные Авито изменились. Повторите проверку.');
              av_prepare_selection($params,$patch,$batch['picked_hash'],$back(),false,$proof);
              return;
            }
            avito_upload('verified',selection:$batch,receipt:$receipt);
            $msg='Авито принял запрос. На обработку передано '.av_n($batch['requested'],'выбранное объявление','выбранных объявления','выбранных объявлений').'. Результат появится в «Истории загрузок».';
          } catch(AvitoUploadPending|AvitoReviewUnavailable|AvitoStatusConflict $e) {
            if ($ajax) throw $e;
            av_wait_selection($params,$patch,$batch['picked_hash'],$back(),$e);
            return;
          } catch(AvitoSelectionChanged $e) {
            if ($ajax) throw $e;
            av_recheck_picked($batch,$batch['proof']['patch']??'',$back());
            return;
          } catch(AvitoLaunchUnconfirmed $e) {
            $kind='warn'; $msg=$e->getMessage();
          }
          $_SESSION[$lastKey]=['uid'=>$batch['uid'],'account'=>$batch['proof']['account'],'until'=>time()+3600,'nonce'=>$batch['nonce'],'kind'=>$kind];
          break;
        }
        if ($intent==='send_verified') throw new DomainException('Сначала сверьте выбор с последней загрузкой Авито.');
        if (in_array($intent,['verify_selection','selection_prices'],true)) {
          if (!is_owner() || $batch['scope']!=='picked' || !avito_configured())
            throw new DomainException('Доступно владельцу после проверки выбранных товаров.');
          $params=array_intersect_key($batch,array_flip(['ids','category','brand','history','multiple']));
          if (empty($batch['ready_ids']) || empty($batch['ready_hash']))
            throw new DomainException('Нет готовых товаров. Исправьте замечания у выбранных карточек.');
          $params['ids']=$batch['ready_ids'];
          $active=$batch['ready_active']??0;
          $fields=$_POST['fields']??[];
          $mode=$_POST['edit_mode']??($active?'':'new');
          $source=$_POST['price_source']??'';
          if (!is_array($fields) || !is_string($source) || !is_string($mode) || isset($_POST['patch']))
            throw new DomainException('Повторите выбор полей.');
          $patch='';
          if ($intent==='selection_prices') {
            if (!$active || !isset(avito_selection_price_labels()[$source])) throw new DomainException('Проверьте выбор цен.');
          } elseif ($mode==='fields' && $active) {
            $patch=avito_edit_token($fields,in_array('price',$fields,true)?$source:'');
          } elseif ($mode==='new' && !$active && !$fields) {
            if ($source!=='') $patch=avito_edit_token(['price'],$source);
          } elseif ($mode==='retry' && ($batch['history']??'')==='limited' && !$fields) {
            $patch='retry';
          } elseif ($mode!=='full' || !$active || $fields) {
            throw new DomainException('Выберите поля для изменения или режим «Карточка целиком».');
          }
          if ($intent==='selection_prices' || ($active===count($params['ids']) && $fields===['price'])) {
            av_open_review($params+['scope'=>'prices','percent'=>0.0,'undo'=>false,'chosen_prices'=>true,'price_source'=>$source],$back());
            return;
          }
          av_prepare_selection($params,$patch,$batch['ready_hash'],$back(),$ajax);
          return;
        }
        if (!empty($batch['chosen_prices']) && $intent!=='direct') throw new DomainException('В этом режиме можно передать только выбранные цены.');
        if ($intent==='direct' && ($batch['scope']!=='prices' || !is_owner() || !avito_configured()))
          throw new DomainException('Передать только цены может владелец подключённого кабинета.');
        if ($intent==='page') {
          if ($batch['scope']!=='picked') throw new DomainException('Сначала выберите товары.');
          $params=array_intersect_key($batch,array_flip(['scope','ids','category','brand','history','multiple','picked_hash']));
          av_open_review($params+['page'=>max(1,(int)($_POST['individual_page']??1))],$back());
          return;
        }
        if ($intent==='combine') {
          if ($batch['scope']!=='picked') throw new DomainException('Сначала проверьте выбранные товары.');
          av_open_review(['scope'=>'selected','refresh_others'=>($_POST['refresh_others']??'')==='1','ids'=>$batch['ids'],'category'=>$batch['category'],'brand'=>$batch['brand']??0,'history'=>$batch['history']??'','multiple'=>$batch['multiple']??'','picked_hash'=>$batch['picked_hash']],$back());
          return;
        }
        if ($batch['scope']==='picked' && $intent!=='download')
          throw new DomainException('Файл выбранных товаров доступен только для скачивания. Сначала проверьте общий XML.');
        if ($intent!=='download' && !empty($batch['ack']) && ($_POST['ack']??'')!=='1')
          throw new DomainException('Подтвердите изменения в общем XML перед сохранением.');
        if ($intent==='save' && !empty($batch['protected']) && !is_owner()) throw new DomainException('Защищённый файл сохраняет владелец.');
        if ($intent==='send' && (!avito_configured() || !setting_raw('avito_profile') || avito_upload_wait() || !empty(setting_raw('avito_online')['hold']))) throw new DomainException('Запуск сейчас недоступен. Проверьте подключение и время последней отправки.');
        if ($intent!=='download') unset($_SESSION[$key]);
        if ($intent==='direct' && !empty($batch['chosen_prices'])) $batch['price_read']=avito_selection_price_snapshot($batch['ids']);
        try {
          $f=avito_feed_build(false,$batch+['intent'=>$intent]);
        } catch (AvitoSelectionChanged $e) {
          if ($ajax || $intent!=='direct' || empty($batch['chosen_prices'])) throw $e;
          avito_catalog_reset();
          $params=array_intersect_key($batch,array_flip(['scope','ids','category','brand','history','multiple','percent','undo','chosen_prices','price_source']));
          av_open_review($params+['rechecked'=>true],$back());
          return;
        }
        if ($intent==='download') av_xml_output($f['stream'],true,$batch['scope']==='picked');
        $change=$f['changes'];
        $msg='XML сохранён. Всего '.$f['count'].', добавлено '.$change['added'].', обновлено '.$change['changed'].', исключено '.$change['removed'].'. ';
        if ($f['retained']) $msg.='Прежних версий из-за ошибок — '.$f['retained'].'. ';
        if (!empty($batch['chosen_prices'])) $msg='Подготовлены цены выбранных товаров. XML не менялся.';
        avito_log($msg);
        if ($intent==='direct') {
          $task=$f['direct'];
          $_SESSION['av_direct_'.shop_id('avito')]=$task+['uid'=>(int)admin_user()['id'],'until'=>time()+1800,
            'checksum'=>$f['checksum'],'done'=>0,'account'=>hash('sha256',serialize(avito_credentials()))];
          a_head('Передача цен','/avito'); ?>
          <section class="a-card" data-price-transfer data-token="<?= h($task['token']) ?>" data-endpoint="/admin/avito/act">
            <h1>Передача цен в Авито</h1>
            <p><?= !empty($batch['chosen_prices'])?'Общий файл не менялся.':'XML сохранён.' ?> Оставьте вкладку открытой. Отправляем цены по пять объявлений за раз. Обработка общего файла в Авито не запускается.</p>
            <progress value="0" max="<?= count($task['remaining']) ?>"></progress>
            <p role="status">Начинаем передачу…</p>
            <button type="button" class="a-btn a-btn-soft" data-price-stop>Остановить после текущей группы</button>
            <a class="a-btn a-btn-ghost" href="<?= h($back()) ?>">К объявлениям</a>
          </section>
          <?php a_foot();return;
        }
        if ($intent==='save') { $msg.='Ручной запуск на Авито не запрашивался.'; break; }
        ($GLOBALS['avito_progress'])('Запрашиваем загрузку у Авито');
        $result=avito_send_notice($f);
        setting_save('avito_send_result',$result+['at'=>now(),'count'=>$f['count']]);
        $msg.=$result['message']; $kind=$result['state']==='accepted'?'ok':'warn';
        break;
      case 'auto_enable':
        if(!is_owner())throw new DomainException('Настройка доступна владельцу.');
        if (!empty(setting_raw('avito_online')['hold']) || !avito_configured() || ($_POST['all_confirm']??'')!=='all')
          throw new DomainException('Для автопубликации всего каталога нужны подключённый кабинет, разрешение общего файла и подтверждение владельца.');
        avito_require_complete_import(true);
        $state=avito_verify_source();
        if ($state['state']!=='verified'||empty($state['enabled'])||!empty($state['other_feeds']))
          throw new DomainException('Автопубликация не включена. '.$state['message']);
        $prior=['mode'=>$s['mode'],'enabled'=>$s['enabled']];
        avito_settings_save(['mode'=>'all','enabled'=>true]);avito_catalog_reset();
        try { $f=avito_feed_build(); }
        catch (Throwable $error) { avito_settings_save($prior);throw $error; }
        $msg='Включена автопубликация всего каталога по расписанию Авито. В файле — '.$f['count'].'.';
        break;
      case 'verify_source':
        $res=avito_verify_source();$msg=$res['message'];$kind=$res['state']==='verified'&&!empty($res['enabled'])?'ok':'warn';break;
      case 'stock_review':
      case 'stock_apply':
        if (!is_owner()) throw new DomainException('Остатки меняет владелец.');
        require_once APP_DIR.'/lib/avito_stock.php';
        $applied = $act==='stock_apply';
        $stock = $applied
          ? avito_stock_apply((string)($_POST['nonce'] ?? ''),'avito_api')
          : avito_stock_review($_POST,'avito_api');
        $stockBack = count($stock['ads'])===1
          ? '/admin/avito/preview/'.reset($stock['ads'])['product_id'].'#av-stock'
          : '/admin/avito/settings#av-stock';
        a_head('Остатки на Авито','/avito');
        ?>
        <section class="a-card av-feed-review">
          <p class="av-crumbs"><a href="<?= h($stockBack) ?>">К остаткам</a> · <?= h(shop_list('avito')[shop_id('avito')]) ?></p>
          <h1><?= $applied?'Ответ Авито по остаткам':'Проверка остатков на Авито' ?></h1>
          <p class="a-muted">Доступное количество указано за вычетом брони. Отметку «Несколько штук в наличии» возвращает Авито. Изменение количества не гарантирует её включения.</p>
          <dl class="av-feed-diff">
          <?php foreach ($stock['ads'] as $remote=>$item):
            $state = ($applied ? $stock['after'] : $stock['before'])[$remote] ?? null;
            $accepted = $stock['accepted'][$remote] ?? null; ?>
            <div>
              <dt><a href="/admin/avito/preview/<?= (int)$item['product_id'] ?>#av-stock"><?= h($item['sku']) ?></a><br><span class="a-muted">Авито №<?= $remote ?></span></dt>
              <dd>
                <?php if ($item['quantity']!==null): ?>
                  <span><?= $applied?'Запрошено':'Новый остаток' ?> <strong><?= $item['quantity'] ?> шт.</strong></span>
                  <?php if ($applied): ?><span><?= $accepted===true?'Авито приняло количество':($accepted===false?'Авито отклонило изменение':'Нет подтверждения. Проверьте объявление перед повтором.') ?></span><?php endif; ?>
                <?php else: ?><span class="a-muted">Только проверка</span><?php endif; ?>
                <?php if ($state===null): ?>
                  <span class="a-flash a-flash-warn">Авито не вернуло остаток. Проверьте объявление и доступ к управлению остатками в кабинете.</span>
                <?php else: ?>
                  <span>Доступно <b><?= $state['out']?'нет в наличии':($state['unlimited']?'без ограничения':$state['quantity'].' шт.') ?></b></span>
                  <span>«Несколько штук в наличии» <b><?= $state['multiple']?'включено':'выключено' ?></b></span>
                <?php endif; ?>
              </dd>
            </div>
          <?php endforeach; ?>
          </dl>
          <?php if (!$applied && $stock['nonce']!==''): ?>
            <p>Авито заменит количество в выбранных объявлениях. XML и карточки сайта останутся прежними.</p>
            <form method="post" action="/admin/avito/act" class="av-btns">
              <?= csrf_field() ?><input type="hidden" name="act" value="stock_apply"><input type="hidden" name="nonce" value="<?= h($stock['nonce']) ?>">
              <input type="hidden" name="back" value="<?= h($stockBack) ?>">
              <button class="a-btn a-btn-primary">Обновить остатки на Авито (<?= count($stock['updates']) ?>)</button>
              <a class="a-btn a-btn-soft" href="<?= h($stockBack) ?>">Отмена</a>
            </form>
          <?php else: ?>
            <?php if (!$applied && array_filter(array_column($stock['ads'],'quantity'))): ?>
              <p class="a-flash a-flash-warn">Ничего не отправлено. Для изменения остатка оставьте только товары с подтверждёнными данными Авито.</p>
            <?php endif; ?>
            <a class="a-btn a-btn-soft" href="<?= h($stockBack) ?>">К остаткам</a>
          <?php endif; ?>
        </section>
        <?php a_foot(); return;
      case 'document_confirm':
        if(!is_owner()) throw new DomainException('Подтверждать сведения о документах может владелец.');
        $id = (int)($_POST['id'] ?? 0);
        $confirmed = ($_POST['confirmed'] ?? '') === '1';
        avito_save_documents_confirmation([$id], (int)admin_user()['id'], $confirmed, (string)($_POST['context'] ?? ''));
        $msg = $confirmed ? 'Подтверждение сохранено.' : 'Подтверждение снято.';
        break;
      case 'refresh_tree':
        if (!is_owner()) throw new DomainException('Обновлять дерево категорий может владелец.');
        $msg = 'Дерево Авито обновлено. Найдено разделов запчастей и аксессуаров: ' . avito_refresh_tree() . '.';
        break;
      case 'add_leaf':
        if(!is_owner())throw new DomainException('Добавлять разделы может владелец.');
        avito_add_leaf(trim((string)($_POST['slug']??'')));$msg='Раздел добавлен. Выберите его у категории и сопоставьте поля.';break;
      case 'refresh_schema':
        if (!is_owner()) throw new DomainException('Обновлять схему может владелец.');
        @set_time_limit(300);$r=avito_schema_refresh();$msg='Обновлено разделов: '.$r['ok'].'. '.implode(' · ',$r['errors']);$kind=$r['errors']?'warn':'ok';break;
      case 'sync':
        $r = avito_sync_statuses();
        if ($r['error']) { $msg = $r['error']; $kind = 'err'; }
        elseif (!empty($r['unchecked'])) { $kind='warn'; $msg='Нет данных об объявлениях — '.(int)$r['unchecked'].'. Нажмите «Обновить статусы» через минуту. Если это не поможет, обратитесь к техническому специалисту.'; }
        else { $msg = 'Статусы обновлены: ' . av_n($r['items'], 'объявление', 'объявления', 'объявлений') . '.'; if(!empty($r['live_error']) || !empty($r['report_error'])) { $msg.=' Часть данных недоступна. Через минуту обновите статусы. Если ошибка повторится, обратитесь к техническому специалисту.';$kind='warn'; } }
        break;
      case 'check':
        $r = avito_check(!empty($_POST['details']));
        if ($r['error']) { $msg = $r['error']; $kind = 'err'; } else $msg = 'Ключи API действуют. Проверка тарифа не требуется.';
        break;
      case 'manual_connect':
        if (!is_owner()) throw new DomainException('Подключать профиль Авито может владелец.');
        if (empty($_POST['confirmed'])) throw new DomainException('Подтвердите, что ссылка уже добавлена в кабинете Авито.');
        $f = avito_feed_build();
        if ($f['count'] < 1) throw new DomainException('Файл пуст. Сначала подготовьте готовые товары.');
        avito_profile_confirm_manual();
        $msg = 'Ссылка отмечена как подключённая. Теперь можно отправлять товары с основного экрана; расписание проверьте в кабинете Авито.';
        break;
      case 'connect':
        if (!is_owner()) throw new DomainException('Подключать профиль Авито может владелец.');
        avito_feed_build();
        avito_profile_connect(!empty($_POST['agree']));
        $msg = 'Файл сайта подключён к профилю автозагрузки Авито.';
        break;
      default: throw new DomainException('Неизвестное действие.');
    }
  } catch (Throwable $e) {
    $msg = $e instanceof DomainException ? $e->getMessage() : avito_human_error($e);
    $kind = 'err';
    if ($act==='publish' && ($scope??'')==='picked' && $e instanceof AvitoBuildBusy && !empty($ids))
      $_SESSION['av_restore_'.shop_id('avito')]=implode(',',$ids);
    if ($act==='apply_xml' && isset($batch['ids'],$batch['nonce']) && ($intent==='verify_selection' || ($intent==='send_verified' && !empty($confirmedSelection)))
        && hash_equals($batch['nonce'],(string)($_POST['nonce']??'')) && $batch['uid']===(int)admin_user()['id']) {
      $_SESSION['av_restore_'.shop_id('avito')]=implode(',',array_map('intval',$batch['ids']));
      if ($intent==='verify_selection') $msg='Отправка не началась. '.$msg;
    }

    if ($ajax) json_out(['ok' => false, 'msg' => $msg], $e instanceof DomainException ? 200 : 500);
  }
  if ($ajax) json_out(['ok' => true, 'msg' => $msg]);
  flash(av_notice($msg,$kind,is_owner()), $kind);
  redirect($back());
}

/* ================= файл (просмотр) ================= */
if ($sub === 'feed') {
  try {
    $draft=avito_feed_build(false,['intent'=>'download','scope'=>'current']);
    av_xml_output($draft['stream'],isset($_GET['download']));
  } catch (DomainException $e) {
    flash(h('XML пока недоступен. '.$e->getMessage()), 'warn');
    redirect('/admin/avito', 303);
  }
}

/* ================= коды товара ================= */
if ($sub === 'codes') {
  $generation = (string)q_val('SELECT token FROM catalog_generation WHERE id=1');
  $products = products_all(true); $cats = categories_all(false);
  $visibleOnly=!empty($_GET['visible']);
  $onSite=static fn(array $p): bool=>!empty($p['published']) && ($cats[(int)$p['category_id']]['published'] ?? true);
  $sources = mp_product_sources(array_keys($products));
  foreach ($products as $id => &$product) $product['_mp_sources'] = $sources[$id] ?? [];
  unset($product);
  $saved = (array)(setting_raw('avito_product_codes') ?: []);
  require_once APP_DIR.'/lib/xlsx.php';
  if (isset($_GET['download'])) {
    $out = new AdminTableExport('avito-product-codes','Коды товара',['id','sku','TNVED','OKPD2']);
    foreach ($products as $id => $p) {
      $values = avito_codes($p)['values'];
      $out->row([(int)$id,$p['sku'],$values['TNVED'] ?? '',$values['OKPD2'] ?? '']);
    }
    $out->download();
  }
  if (a_require_post()) {
    if (!is_owner()) { flash('Коды товара может подтверждать владелец.', 'err'); redirect('/admin/avito/codes'); }
    try {
      $op = (string)($_POST['op'] ?? ''); $changes = [];
      if ($op === 'import') {
        $f = $_FILES['codes_csv'] ?? [];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($f['size'] ?? 0) > 4000000 || !is_uploaded_file($f['tmp_name'])) throw new DomainException('Выберите файл Excel или CSV до 4 МБ.');
        $fp = fopen($f['tmp_name'], 'r'); if (!$fp) throw new DomainException('Не удалось прочитать таблицу.');
        try {
          $excel = fread($fp,2)==='PK';
          rewind($fp);
          if ($excel) {
            try { $records = xlsx_rows($f['tmp_name'], ['Коды товара'], 50002); }
            catch (Throwable $e) { throw new DomainException('Не удалось прочитать Excel. Скачайте и заполните новый шаблон.'); }
            $header = array_shift($records);
          } else {
            $header = fgetcsv($fp, 0, ';', '"', '');
            if ($header) $header[0] = preg_replace('~^\xEF\xBB\xBF~', '', (string)$header[0]);
            $records = (static function () use ($fp) {
              while (($v = fgetcsv($fp, 0, ';', '"', '')) !== false) yield $v;
            })();
          }
          if ($header !== ['id','sku','TNVED','OKPD2']) throw new DomainException('Скачайте шаблон кодов из этого раздела и сохраните заголовки без изменений.');
          $line = 1; $seen = [];
          foreach ($records as $v) {
            $line++; if ($line > 50001) throw new DomainException('Слишком много строк.');
            if (!$v || $v === [null]) continue;
            if ($excel) $v = array_pad($v,4,'');
            if (count($v) !== 4 || !ctype_digit($v[0])) throw new DomainException('Строка ' . $line . ': неверный формат.');
            $id = (int)$v[0]; $sku = (string)($products[$id]['sku'] ?? '');
            if (!isset($products[$id]) || ($v[1] !== $sku && ($excel || $v[1] !== table_csv_text($sku)))) throw new DomainException('Строка ' . $line . ': ID и артикул не совпадают с каталогом.');
            if (isset($seen[$id])) throw new DomainException('Строка ' . $line . ': повтор товара.');
            $seen[$id] = true;
            try { $pair = avito_import_code_pair($products[$id], (string)$v[2], (string)$v[3]); } catch (DomainException $e) { throw new DomainException('Строка ' . $line . ': ' . $e->getMessage()); }
            if ($pair) $changes[$id] = $pair + ['sku' => $sku]; // пустая строка ничего не стирает
          }
        } finally { fclose($fp); }
      } elseif ($op === 'set' || $op === 'clear') {
        $ids = array_unique(array_map('intval', (array)($_POST['ids'] ?? [])));
        if ($op==='set' && !empty($_POST['all_filtered'])) {
          $filterCat=(int)($_GET['cat']??0); $filterQ=mb_strtolower(trim(mb_substr((string)($_GET['q']??''),0,100))); $filterMissing=!empty($_GET['missing']);
          if(!$filterCat)throw new DomainException('Для массового назначения выберите конкретную категорию.');
          $ids=[]; foreach($products as $id=>$p) {
            if((int)$p['category_id']!==$filterCat || ($visibleOnly && !$onSite($p)))continue;
            if($filterQ!==''&&!str_contains(mb_strtolower($p['name'].' '.$p['sku']),$filterQ))continue;
            if($filterMissing&&avito_codes($p)['pair'])continue;
            $ids[]=(int)$id;
          }
        }
        if (!$ids) throw new DomainException('Выберите товары.');
        $pair = $op === 'set' ? avito_code_pair((string)($_POST['tnved'] ?? ''), (string)($_POST['okpd2'] ?? '')) : [];
        if ($op === 'set' && !$pair) throw new DomainException('Заполните оба кода.');
        foreach ($ids as $id) {
          if (!isset($products[$id])) throw new DomainException('Товар не найден. Обновите страницу.');
          $changes[$id] = $op === 'clear' ? null : $pair + ['sku' => (string)$products[$id]['sku']];
        }
      } else throw new DomainException('Неизвестное действие.');
      if ($op !== 'clear' && empty($_POST['confirmed'])) throw new DomainException('Подтвердите, что коды проверены по документам товара.');
      if (!$changes) {
        flash('Сохранено позиций: 0. В таблице нет новых пар кодов.');
      } else {
        foreach ($changes as $id => $pair) {
          if ($pair === null) unset($saved[$id]);
          else $saved[$id] = $pair + ['context'=>avito_code_context($products[$id])];
        }
        shop_save_avito_codes($saved, $generation);
        avito_log('Коды товара: изменено ' . count($changes) . ' позиций.');
        flash('Сохранено позиций: ' . count($changes) . '. Обновите выбранные объявления в разделе «Авито».');
      }
    } catch (Throwable $e) { flash(h($e instanceof DomainException ? $e->getMessage() : 'Сайт не смог сохранить коды. Обратитесь к техническому специалисту.'), 'err'); }
    $returnId = (int)($_POST['return_preview'] ?? 0);
    if ($returnId > 0 && isset($products[$returnId])) redirect('/admin/avito/preview/' . $returnId . '#av-product-codes');
    $query = http_build_query(['q' => mb_substr((string)($_GET['q'] ?? ''),0,100), 'cat' => (int)($_GET['cat'] ?? 0), 'missing' => (int)($_GET['missing'] ?? 0), 'visible'=>(int)$visibleOnly, 'page' => max(1,(int)($_GET['page'] ?? 1))]);
    redirect('/admin/avito/codes?' . $query);
  }
  $q = mb_strtolower(mb_substr(trim((string)($_GET['q'] ?? '')),0,100)); $catId = (int)($_GET['cat'] ?? 0); $missing = !empty($_GET['missing']);
  $rows = []; $complete = 0; $incomplete = 0;
  foreach ($products as $id => $p) {
    $visible=$onSite($p);
    if ($visibleOnly && !$visible) continue;
    $code = avito_codes($p);
    if ($visible) { if ($code['pair']) $complete++; else $incomplete++; }
    if ($catId && $catId !== (int)$p['category_id']) continue;
    if ($q !== '' && !str_contains(mb_strtolower($p['name'] . ' ' . $p['sku']), $q)) continue;
    if ($missing && $code['pair']) continue;
    $rows[$id] = [$p, $code];
  }
  $pages = max(1,(int)ceil(count($rows)/50)); $page = max(1,min($pages,(int)($_GET['page'] ?? 1)));
  $href = fn($n) => '/admin/avito/codes?' . http_build_query(['q'=>$q,'cat'=>$catId,'missing'=>(int)$missing,'visible'=>(int)$visibleOnly,'page'=>$n]);
  $owner = is_owner();
  $codeCell = static function (array $code, string $kind): void {
    $conflicts = $code['conflicts'][$kind] ?? [];
    $alternatives = $code['alternatives'][$kind] ?? [];
    $value = $code['values'][$kind] ?? $code['pair'][$kind] ?? '';
    $entries = $conflicts;
    if (!$conflicts && $value !== '') {
      // Первым всегда показываем выбранный код независимо от порядка ответов API.
      $entries = [$value => $alternatives[$value] ?? $code['origins'][$kind] ?? []] + $alternatives;
    }
    if (!$entries) echo '<span class="av-code-absent">Нет кода</span>';
    foreach ($entries as $number => $sources) {
      $names = array_unique(array_map('mp_source_label', (array)$sources));
      $choice = !$conflicts && count($entries) > 1 ? ((string)$number === (string)$value ? 'Выбран' : 'Не выбран') : ''; ?>
      <div class="av-code-value">
        <b><?= h($number) ?></b>
        <?php if ($choice || $names): ?><small><?= h(implode(' · ', array_filter([$choice, implode(', ', $names)]))) ?></small><?php endif; ?>
      </div>
    <?php }
  };
  a_head('Авито · Коды товара', '/avito'); ?>
  <div class="a-page-head audit-title">
    <div><h1>Коды товара</h1><p class="a-muted">ТН ВЭД и ОКПД 2 для автозагрузки Авито</p></div>
    <div class="a-head-btns">
      <a class="a-btn a-btn-ghost" href="/admin/avito/audit">Проверка каталога</a>
      <a class="a-btn a-btn-soft" href="/admin/avito/codes?download=1">Шаблон CSV</a>
      <a class="a-btn a-btn-soft" href="/admin/avito/codes?download=1&amp;format=xlsx">Шаблон Excel</a>
    </div>
  </div>
  <?= av_tabs('/codes') ?>
  <div class="av-codes">
    <section class="a-card av-code-tools">
      <h2>Коды товаров на витрине</h2>
      <p><a href="/admin/avito/codes?visible=1">На витрине · <b><?= $complete+$incomplete ?></b></a> &nbsp;
        Полная пара · <b><?= $complete ?></b> &nbsp;
        <a href="/admin/avito/codes?visible=1&amp;missing=1">Без полной пары · <b><?= $incomplete ?></b></a></p>
      <p class="audit-note">Сначала учитываются коды, подтверждённые владельцем, затем данные Wildberries, Ozon и Яндекс Маркета. Если значения различаются, в таблице виден выбор для каждого кода. Сверьте пару с документами поставщика и требованиями Авито.</p>
      <?php if ($owner): ?>
      <details>
        <summary>Импортировать коды из Excel или CSV</summary>
        <p>Оставьте ID и артикул без изменений. Для исправляемых товаров заполните оба столбца TNVED и OKPD2. В Excel выберите тип «Текст», чтобы сохранить нули.</p>
        <p class="audit-note">Размер файла до 4 МБ. Для CSV используйте UTF-8 и разделитель «точка с запятой». Пустые и неизменённые строки пропускаются. При ошибке весь импорт отменяется.</p>
        <form method="post" action="<?= h($href($page)) ?>" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="op" value="import">
          <label class="a-field"><span>Файл Excel или CSV</span><input type="file" name="codes_csv" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></label>
          <label class="av-chk"><input type="checkbox" name="confirmed" value="1" required>Я проверил коды и допустимость пары для каждого товара.</label>
          <button class="a-btn a-btn-primary" type="submit">Импортировать коды</button>
        </form>
      </details>
      <?php endif; ?>
    </section>
    <form class="a-filters audit-search av-code-search" method="get" action="/admin/avito/codes">
      <?php if ($visibleOnly): ?><input type="hidden" name="visible" value="1"><?php endif; ?>
      <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" maxlength="100" placeholder="Артикул или название" aria-label="Артикул или название" value="<?= h($q) ?>"></label>
      <select name="cat" aria-label="Категория товара">
        <option value="0">Все категории</option>
        <?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $catId === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
      </select>
      <label class="av-chk"><input type="checkbox" name="missing" value="1"<?= $missing ? ' checked' : '' ?>>Без полной пары</label>
      <button class="a-btn a-btn-primary">Показать</button>
    </form>
    <div class="audit-heading audit-summary">
      <h2><?= $rows ? av_n(count($rows), 'товар', 'товара', 'товаров') : 'Товары не найдены' ?></h2>
      <span><?= $visibleOnly ? 'Только на витрине' : 'Включая скрытые товары' ?></span>
      <?php if ($q !== '' || $catId || $missing || $visibleOnly): ?><a href="/admin/avito/codes">Сбросить фильтры</a><?php endif; ?>
      <?php if ($pages > 1): ?><span>Страница <?= $page ?> из <?= $pages ?></span><?php endif; ?>
    </div>
    <?php if ($rows): ?>
    <form class="a-card av-code-table" method="post" action="<?= h($href($page)) ?>" data-code-form>
      <?php if ($owner): ?>
        <?= csrf_field() ?>
        <details id="code-actions">
          <summary>Назначить общую пару кодов · <output data-code-count>Выбрано 0</output></summary>
          <p>Отметьте только товары с одинаковой парой кодов. Для разных пар используйте шаблон CSV.</p>
          <div class="a-row2">
            <?= a_field('tnved', 'ТН ВЭД', '', ['required'=>true, 'attrs'=>' inputmode="numeric" maxlength="10"', 'placeholder'=>'10 цифр']) ?>
            <?= a_field('okpd2', 'ОКПД 2', '', ['required'=>true, 'attrs'=>' maxlength="20"', 'placeholder'=>'00.00.00.000']) ?>
          </div>
          <?php if ($catId): ?>
          <label class="av-chk"><input type="checkbox" name="all_filtered" value="1" data-total="<?= count($rows) ?>">Назначить пару всем товарам на всех страницах по текущему фильтру (<?= count($rows) ?>)</label>
          <?php endif; ?>
          <label class="av-chk"><input type="checkbox" name="confirmed" value="1" required>Я сверил коды с документами выбранных товаров.</label>
          <div class="av-btns">
            <button class="a-btn a-btn-primary" type="submit" name="op" value="set">Применить пару</button>
            <button class="a-btn a-btn-ghost" type="submit" name="op" value="clear" formnovalidate data-confirm="Сбросить ручные коды у отмеченных товаров? Будут использоваться данные площадок и карточки товара.">Сбросить ручные коды отмеченных</button>
          </div>
        </details>
      <?php endif; ?>
      <table aria-label="Коды и источники по товарам">
        <thead><tr><th scope="col">Товар</th><th scope="col">ТН ВЭД</th><th scope="col">ОКПД 2</th><th scope="col">Источник и проверка</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($rows, ($page-1)*50, 50, true) as $id => [$p,$code]):
          $id = (int)$id;
          $preview = '/admin/avito/preview/'.$id; ?>
          <tr id="codes-<?= $id ?>" data-code-product="<?= $id ?>">
            <th scope="row">
              <div class="av-code-name">
                <?php if ($owner): ?><label class="av-code-choice"><input type="checkbox" name="ids[]" value="<?= $id ?>" aria-label="Выбрать <?= h($p['sku']) ?>"></label><?php endif; ?>
                <div><a href="<?= $preview ?>"><?= h($p['name']) ?></a><small>Арт. <?= h($p['sku']) ?> · ID <?= $id ?><?= !$onSite($p) ? ' · Скрыт' : '' ?></small></div>
              </div>
            </th>
            <td data-kind="TNVED"><span class="av-code-label" aria-hidden="true">ТН ВЭД</span><?php $codeCell($code,'TNVED'); ?></td>
            <td data-kind="OKPD2"><span class="av-code-label" aria-hidden="true">ОКПД 2</span><?php $codeCell($code,'OKPD2'); ?></td>
            <td>
              <?php if ($code['conflicts']): ?><b class="av-code-conflict">Разные значения</b><?php endif; ?>
              <p><?= h($code['source']) ?></p>
              <div class="audit-actions">
                <?php if ($owner): ?><a href="<?= $preview ?>#av-product-codes">Сверить коды</a><?php endif; ?>
                <a href="/admin/avito/audit?q=<?= rawurlencode($p['sku']) ?>#audit-<?= $id ?>">Проверка</a>
                <?php if (admin_can('products')): ?><a href="/admin/products/<?= $id ?>">Карточка</a><?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <nav class="audit-heading" aria-label="Страницы и выбор товаров">
        <?php if ($page > 1): ?><a class="a-btn a-btn-soft" href="<?= h($href($page-1)) ?>">Назад</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="a-btn a-btn-soft" href="<?= h($href($page+1)) ?>">Далее</a><?php endif; ?>
        <?php if ($owner): ?><button class="a-btn a-btn-primary" type="button" data-show-code-actions hidden>К выбранным товарам</button><?php endif; ?>
      </nav>
    </form>
    <?php else: ?><p class="audit-note">Измените запрос или сбросьте фильтры.</p><?php endif; ?>
  </div>
  <?php a_foot(); return;
}

/* ================= проверка всего каталога ================= */
if ($sub === 'audit') {
  require __DIR__.'/avito-audit.php';
  return;
}

/* ================= предпросмотр объявления ================= */
if ($sub === 'preview') {
  $id = (int)($a[2] ?? 0);
  $cat = avito_catalog(viewCache:true, viewProduct:$id);
  if (!isset($cat[$id])) { http_response_code(404); a_head('Не найдено', '/avito'); echo '<div class="a-card"><h1>Товар не найден</h1><p><a href="/admin/avito">К объявлениям Авито</a></p></div>'; a_foot(); return; }
  $row = $cat[$id]; $ad = $row['ad']; $st = avito_status($row); $p = $row['p'];
  $labels=av_field_labels($p);
  a_head('Авито · ' . $p['sku'], '/avito');
  ?>
  <div class="a-page-head"><div><p class="av-crumbs"><a href="/admin/avito">Авито</a> · предпросмотр объявления</p><h1><?= h($ad['Title'] ?? $p['name']) ?></h1>
    <p class="a-muted"><?= h($p['sku']) ?> · <span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span></p></div>
    <div class="a-head-btns"><?php if (admin_can('products')): ?><a class="a-btn a-btn-soft" href="/admin/products/<?= $id ?>">Карточка товара</a><?php endif; ?><a class="a-btn a-btn-primary" href="/admin/avito?q=<?= h(rawurlencode($p['sku'])) ?>#av-<?= $id ?>">Цена и выгрузка</a></div></div>
  <div id="av-issues">
  <?php if (!empty($row['schema_missing'])): ?>
    <p class="a-flash a-flash-warn">Карточка ожидает схему Авито. <a href="/admin/avito/categories">Открыть категории</a></p>
  <?php elseif ($row['problems']): ?>
    <section class="a-card">
      <h2>Что мешает выгрузке</h2>
      <ul class="import-results"><?php foreach ($row['problems'] as $issue): ?><li><?= h($issue) ?></li><?php endforeach; ?></ul>
    </section>
  <?php else: ?>
    <?php if ($row['base_reason']!=='' || !empty($row['item']['excluded'])): ?>
      <p class="a-flash a-flash-warn"><?= h($row['reason'] ?: $row['base_reason']) ?></p>
    <?php else: ?><p class="a-flash a-flash-ok">Локальная проверка XML пройдена.</p><?php endif; ?>
  <?php endif; ?>
  <?php if ($st['why'] && in_array($st['k'], ['rejected','hidden'], true)): ?><p class="a-hint"><b>Последний ответ Авито</b> <?= h($st['why']) ?></p><?php endif; ?>
  <?php if ($row['warnings']): ?><details class="a-card">
    <summary>Замечания (<?= count($row['warnings']) ?>)</summary>
    <ul class="import-results"><?php foreach ($row['warnings'] as $issue): ?><li><?= h($issue) ?></li><?php endforeach; ?></ul>
  </details><?php endif; ?>
  </div>
  <?php if ($row['reason']): ?><div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span><?= h($row['reason']) ?></span></div><?php endif; ?>
  <?php $notes=setting_raw('avito_report_notes');$history=$notes['items'][$row['item']['ad_id']]??[];if($history):?><details class="a-card"><summary>Сообщения последнего отчёта Авито (история)</summary><?php foreach($history as $note):?><p><?= h(($note['title']??'').' '.($note['description']??'')) ?></p><?php endforeach;?></details><?php endif;?>
  <?php if (is_owner() && ($row['item']['avito_status'] ?? '')==='active' && !empty($row['item']['avito_id']) && empty($row['item']['excluded'])): ?>
    <form class="a-card" id="av-stock" method="post" action="/admin/avito/act">
      <?= csrf_field() ?><input type="hidden" name="act" value="stock_review"><input type="hidden" name="product_id" value="<?= $id ?>">
      <input type="hidden" name="back" value="/admin/avito/preview/<?= $id ?>#av-stock">
      <h2>Остаток на Авито</h2>
      <p class="a-muted">Отметку «Несколько штук в наличии» можно проверить здесь. Включите её без точного числа в редакторе Авито.</p>
      <?php if (!$avitoHold && $p['stock']==='in' && $s['availability']!=='Под заказ'): ?>
        <?= a_field('quantity','Новый остаток, шт.','',['optional'=>true,'attrs'=>' inputmode="numeric" maxlength="6"','hint'=>'Укажите фактическое количество от 1 до 999999 или оставьте поле пустым для проверки.']) ?>
      <?php else: ?>
        <input type="hidden" name="quantity" value="">
        <?php if (!$avitoHold): ?><p class="a-hint">Доступна только проверка. Для изменения остатка проверьте наличие в «Товарах» и настройку «Доступность» в Авито.</p><?php endif; ?>
      <?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-soft">Проверить остаток</button><a href="/admin/avito/settings#av-stock">Все остатки Авито</a></div>
    </form>
  <?php endif; ?>
  <?php if (is_owner()): $codes = avito_codes($p); ?>
  <form class="a-card" id="av-product-codes" method="post" action="/admin/avito/codes">
    <div class="a-card-head"><h2>Коды товара</h2><a href="/admin/avito/codes?q=<?= h(rawurlencode($p['sku'])) ?>">Импорт CSV</a></div>
    <?= csrf_field() ?>
    <input type="hidden" name="ids[]" value="<?= $id ?>">
    <input type="hidden" name="return_preview" value="<?= $id ?>">
    <p class="a-muted">Источник: <?= h($codes['source']) ?>. Сверьте коды с документами именно этой детали.</p>
    <?php if (empty($codes['values']['OKPD2']) && ($matches = avito_wb_code_matches($p))): ?>
      <div class="a-flash a-flash-warn">
        <div><strong>У другой карточки WB совпал штрихкод.</strong>
          <?php foreach ($matches as $match): ?>
            <p><a href="/admin/avito/preview/<?= (int)$match['product_id'] ?>#av-product-codes"><?= h($match['offer_code']) ?> · WB <?= h($match['external_id']) ?></a>
              · ТН ВЭД <?= h(implode(', ', $match['codes']['TNVED'] ?? ['—'])) ?>
              · ОКПД 2 <?= h(implode(', ', $match['codes']['OKPD2'] ?? ['—'])) ?></p>
          <?php endforeach; ?>
          Сравните артикулы, комплектацию и документы. Коды не перенесены. Если это тот же товар, выгружайте только одну карточку.
        </div>
      </div>
    <?php endif; ?>
    <?php foreach ($codes['conflicts'] as $kind => $candidates): ?>
      <p class="a-hint"><?= $kind === 'TNVED' ? 'ТН ВЭД' : 'ОКПД 2' ?>:
      <?php foreach ($candidates as $value => $sources): ?>
        <span class="a-pill a-pill-warn"><?= h($value) ?> · <?= h(implode(', ', array_map('mp_source_label', $sources))) ?></span>
      <?php endforeach; ?></p>
    <?php endforeach; ?>

    <div class="a-grid2">
      <?= a_field('tnved', 'ТН ВЭД ЕАЭС', $codes['values']['TNVED'] ?? '', ['attrs' => ' inputmode="numeric"']) ?>
      <?= a_field('okpd2', 'ОКПД 2', $codes['values']['OKPD2'] ?? '') ?>
    </div>
    <label class="av-chk"><input type="checkbox" name="confirmed" value="1"> Коды проверены по документам товара</label>
    <div class="av-btns">
      <button class="a-btn a-btn-primary" name="op" value="set">Сохранить коды</button>
      <?php if ($codes['source'] === 'Подтверждено в админке'): ?><button class="a-btn a-btn-soft" name="op" value="clear">Вернуть коды из карточки</button><?php endif; ?>
    </div>
  </form>
  <?php endif; ?>
  <?php if (is_owner() && ($row['document_context'] !== '' || !empty(setting_raw('avito_no_documents')[$id]))):
    $confirmed = avito_documents_confirmed($id, $row['document_context']); ?>
  <form class="a-card" method="post" action="/admin/avito/act">
    <h2>Разрешительные документы</h2>
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="document_confirm">
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="context" value="<?= h($row['document_context']) ?>">
    <input type="hidden" name="back" value="/admin/avito/preview/<?= $id ?>">
    <?php if ($row['document_context'] !== ''): ?>
      <label class="av-chk"><input type="checkbox" name="confirmed" value="1"<?= $confirmed ? ' checked' : '' ?>> Подтверждаю, что разрешительные документы, которые я не указал для этого товара, не требуются. Несу ответственность за достоверность данных.</label>
      <p class="a-muted">Сайт добавит отметку в XML при загрузке, если поле доступно для этой карточки. Сверьте документы и маркировку товара перед подтверждением.</p>
    <?php else: ?>
      <p class="a-muted">В текущей схеме Авито поле подтверждения недоступно.</p>
    <?php endif; ?>
    <button class="a-btn a-btn-soft"><?= $row['document_context'] !== '' ? 'Сохранить отметку' : 'Снять прежнее подтверждение' ?></button>
  </form>
  <?php endif; ?>
  <div class="av-pv">
    <section class="a-card av-pv-photos"><h2>Фото <small class="a-muted"><?= count($ad['Images'] ?? []) ?> из <?= AVITO_PHOTOS_MAX ?></small></h2>
      <?php if (!empty($ad['Images'])): ?><ul><?php foreach (array_slice($p['_avito_gallery'] ?? $p['photos'], 0, AVITO_PHOTOS_MAX) as $i => $ph): ?><li><img src="<?= h(img_url($ph, 400)) ?>" alt="Фото <?= $i + 1 ?>"></li><?php endforeach; ?></ul>
      <p class="a-hint">Авито получает фото по ссылкам с сайта в формате JPEG.</p><?php else: ?><p class="a-err">Нет фото — Авито не примет объявление.</p><?php endif; ?>
    </section>
    <section class="a-card"><h2>Поля объявления</h2>
      <p><b>Артикул на сайте</b> · <?= h($p['sku']) ?></p>
      <?php $originals=$row['oem_info']['originals']??[];
        $others=array_diff($row['oem_info']['candidates']??[],$originals); ?>
      <p><b>Номер оригинала в XML</b> · <?= h($ad[$pvTags['original']??'']??'не передаётся') ?></p>
      <?php if ($originals): ?><p><b>Подтверждённые OEM</b> · <?= h(implode(', ',$originals)) ?></p><?php endif; ?>
      <p><b>Источник OEM</b> · <?= h($row['oem_info']['original'] ? $row['oem_info']['source'] : 'Нет подтверждённого OEM') ?></p>
      <?php if ($others): ?><p class="a-muted">Другие номера для сверки · <?= h(implode(', ',$others)) ?></p><?php endif; ?>
      <table class="a-table a-table-compact av-pv-fields"><tbody>
        <?php foreach ($ad as $k => $v): if (in_array($k, ['Images', 'Description', 'CompatibleCars', 'Delivery'], true)) continue; ?>
          <tr><th><?= h($labels[$k] ?? $k) ?></th><td><?= h($k === 'Price' ? av_rub($v) : (is_array($v)?json_encode($v,JSON_UNESCAPED_UNICODE):(string)$v)) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!empty($ad['Delivery'])): ?><tr><th>Доставка</th><td><?= h(implode(', ', $ad['Delivery'])) ?></td></tr><?php endif; ?>
      </tbody></table>
      <?php if (!empty($ad['CompatibleCars'])): ?><h3>Совместимые автомобили</h3><ul class="av-pv-cars"><?php foreach ($ad['CompatibleCars'] as $c): ?><li><?= h($c['Make'] . ' ' . $c['Model'] . ' ' . $c['Generation']) ?></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
    <?php if ($sourcesForPreview = avito_product_sources($p)): ?><div class="a-card av-pv-desc"><?php a_market_product_sources($sourcesForPreview, $id); ?></div><?php endif; ?>
    <?php
      $manualText = avito_description_override($p);
      $description = (string)($ad['Description'] ?? '');
      $draft = $_SESSION['av_description_draft'] ?? null;
      $hasDraft = is_owner() && $draft && $draft[0] === shop_id('avito') && $draft[1] === $id;
      if ($hasDraft) unset($_SESSION['av_description_draft']);
    ?>
    <section class="a-card av-pv-desc" id="av-description">
      <?php $inboundLiveTitle=avito_live_title($row['item']);
        $inboundLivePrice=setting_raw('avito_live_prices')['values'][$row['item']['avito_id']??'']??null;
        if ($inboundLiveTitle!==null): ?>
        <p class="a-muted">Сейчас на Авито · <?= h($inboundLiveTitle) ?><?= $inboundLivePrice!==null?' · '.h(av_rub($inboundLivePrice)):'' ?></p>
      <?php endif; ?>
      <h2>Описание <small class="a-muted"><?= mb_strlen($description) ?> из <?= AVITO_DESC_MAX ?> знаков</small></h2>
      <?php if (is_owner()):
        $versions=setting_raw(avito_inbound_key($id))?:[];
        if ($versions && ($versions[0]['created']??'')===($p['created_at']??'') && $versions[0]['id']===(string)($row['item']['avito_id']??'')): ?>
          <details class="av-diagnostics"<?= $versions[0]['reason']!==''?' open':'' ?>><summary>Версии описания с Авито · <?= count($versions) ?></summary>
          <?php foreach ($versions as $version): ?>
            <p><strong><?= h(['xml'=>'Прежний XML','xlsx'=>'Excel','browser'=>'Карточка Авито','online'=>'Таблица Авито','core'=>'API Авито','public'=>'Опубликовано на Авито'][$version['from']]??'Авито') ?> · <?= h($version['at']) ?></strong></p>
            <?php if ($version['reason']!==''): ?><p><?= h($version['reason']) ?></p><?php endif; ?>
            <div class="av-pv-text"><?= nl2br(h($version['raw'])) ?></div>
            <button type="button" class="a-btn a-btn-soft" data-copy="<?= h($version['raw']) ?>" data-copy-msg="Описание скопировано">Скопировать версию</button>
          <?php endforeach; ?></details>
        <?php endif; endif; ?>
      <?php if ($manualText !== ''): ?>
        <p class="a-muted">Описание только для Авито. На витрине остаётся текст Wildberries. Артикул и OEM обновляются отдельно.</p>
      <?php else:
        $wbText=$sourcesForPreview['wb']['description']??'';
        $hasWbText=is_string($wbText) && trim($wbText)!=='';
        $sourceInfo=avito_description_info($hasWbText ? ['description'=>$wbText]+$p : $p); ?>
        <p class="a-muted">Текст для Авито составлен автоматически по <?= $hasWbText?'описанию Wildberries и данным товара':'данным карточки товара' ?>. Витрина не изменится.<?= $sourceInfo['removed']?' Исключено фрагментов из исходного текста — '.(int)$sourceInfo['removed'].'.':'' ?></p>
      <?php endif; ?>
      <div class="av-pv-text"><?= nl2br(h($description)) ?></div>
      <?php if (is_owner()): ?>
        <details class="av-diagnostics"<?= $hasDraft ? ' open' : '' ?>>
          <summary><?= $manualText !== '' ? 'Изменить своё описание' : 'Сохранить своё описание' ?></summary>
          <p>Здесь можно сохранить свою правку или восстановить текст из истории версий. Ваш текст сохранится при импорте.</p>
          <form method="post" action="/admin/avito/act">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="description_override">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="hidden" name="revision" value="<?= h(avito_description_revision($p)) ?>">
            <input type="hidden" name="back" value="/admin/avito/preview/<?= $id ?>#av-description">
            <?= a_field('description_text', $hasDraft ? 'Несохранённый текст' : 'Текст объявления', $hasDraft ? $draft[2] : $manualText, [
              'type'=>'textarea', 'rows'=>5, 'required'=>true, 'attrs'=>' maxlength="'.AVITO_DESC_MAX.'"',
              'hint'=>'Без рекламы, ссылок и контактов. Строки «Артикул» и «Номера OEM» сайт заменит данными карточки.',
            ]) ?>
            <p class="a-muted">Чтобы отправить текст, после сохранения выберите товар в списке Авито и обновите объявление.</p>
            <div class="av-btns">
              <button type="submit" class="a-btn a-btn-primary">Сохранить своё описание</button>
              <?php if ($manualText !== ''): ?>
                <button type="submit" class="a-btn a-btn-soft" name="restore_auto" value="1" formnovalidate data-confirm="Удалить свой текст и снова составлять описание из данных карточки?">Составлять автоматически</button>
              <?php endif; ?>
            </div>
          </form>
        </details>
      <?php endif; ?>
      <p><a href="/admin/avito/codes?q=<?= h(rawurlencode($p['sku'])) ?>">Коды товара: проверить или заполнить</a></p>
    </section>
  </div>
  <?php
  a_foot();
  return;
}

/* ================= настройки ================= */
if ($sub === 'settings') {
  $stockReport=null;
  if (is_owner()) {
    require_once APP_DIR.'/lib/avito_stock.php';
    $stockReport=avito_stock_summary();
    if (($_SERVER['REQUEST_METHOD']??'')==='GET' && ($_GET['stock_report']??'')==='1') {
      avito_stock_export($stockReport['rows']);
    }
  }
  $err = [];
  $saved = $s;
  $sourceOptions = shop_source_options();
  $savedSources = $shownSources = shop_source_selection($s);
  $attrCodes = array_column(attributes_all(), 'code');
  if (a_require_post()) {
    if (!is_owner()) { flash('Настройки Авито меняет владелец.', 'err'); redirect('/admin/avito/settings'); }
    $in = $_POST;
    $patch = [];
    if (isset($in['source_mode'])) {
      try {
        $shownSources = $patch['source_shops'] = shop_source_input($in, $saved);
      } catch (DomainException $e) {
        $err[] = $e->getMessage();
        if ($in['source_mode'] === 'selected') {
          $requested = array_filter((array)($in['source_shops'] ?? []), 'is_string');
          $shownSources = array_keys(array_intersect_key($sourceOptions, array_flip($requested)));
        } elseif ($in['source_mode'] === 'all') {
          $shownSources = null;
        }
      }
    }
    $cid = trim(post_plain('client_id'));
    if ($cid !== '' && !preg_match('~^[A-Za-z0-9_-]{6,100}$~', $cid)) $err[] = 'client_id — латинские буквы и цифры, как в кабинете Авито.';
    if ($s['client_id']!=='' && $cid!==$s['client_id']) $err[]='Для другого Client ID создайте отдельный кабинет Авито. Так сохранятся объявления прежнего кабинета.';
    if ($cid!=='') foreach(shop_list('avito') as $other=>$name) {
      if ($other===shop_id('avito')) continue;
      $otherId=q_val("SELECT json_extract(value,'$.client_id') FROM settings WHERE key=?",[$other?"shop.$other.avito":"avito"]);
      if ($cid===$otherId || (!$other && cfg('avito_client_id')===$cid)) $err[]='Этот Client ID уже подключён в другом кабинете Авито.';
    }
    $patch['client_id'] = $cid;
    $sec = trim(post_plain('client_secret'));
    if ($sec !== '') { if (!preg_match('~^[A-Za-z0-9_-]{10,200}$~', $sec)) $err[] = 'client_secret — латинские буквы и цифры, как в кабинете Авито.'; else $patch['secret'] = avito_secret_enc($sec); }
    $patch['enabled'] = !empty($in['enabled']);
    $patch['auto_trigger'] = !empty($in['auto_trigger']);
    $patch['mode'] = in_array(($in['mode'] ?? ''), ['selected','all'], true) ? (string)$in['mode'] : ($s['mode'] === 'all' ? 'all' : 'selected');
    if (!$avitoHold && isset($in['wb_policy_form'])) {
      $wantNew=!empty($in['new_wb']) && $patch['mode']==='selected';
      if ($wantNew && empty($saved['new_wb_after']) && empty($in['accept_new_wb']))
        $err[]='Подтвердите возможную оплату размещения будущих товаров WB.';
      $patch['new_wb_after']=$wantNew ? (($saved['new_wb_after']??0) ?: time()) : 0;
    }
    if (!$avitoHold && in_array($in['existing_policy']??'', ['manual','automatic'],true))
      $patch['existing_policy']=$in['existing_policy'];
    if ($avitoHold) {
      if (($patch['enabled'] && !$saved['enabled']) || ($patch['auto_trigger'] && !$saved['auto_trigger'])
          || ($patch['mode'] === 'all' && $saved['mode'] !== 'all')) {
        $err[] = 'Автопубликацию можно включить после возобновления отправки.';
      }
      // The paused form omits the disabled controls. Do not erase an existing schedule.
      foreach (['enabled','auto_trigger','mode'] as $key) $patch[$key] = $saved[$key];
    }
    if (!$avitoHold && $patch['auto_trigger'] && (!$patch['enabled'] || $patch['mode'] !== 'all')) $err[] = 'Для автоматического запуска включите выгрузку всего каталога.';
    if ($patch['mode'] === 'all' && $s['mode'] !== 'all' && empty($in['confirm_auto_catalog'])) $err[] = 'Подтвердите автоматическое добавление всего каталога — размещение на Авито может быть платным.';
    if ($patch['mode']==='all' && $saved['mode']!=='all' && !$err) {
      if (avito_status_review_needed()) $err[]='Обновите статусы Авито перед переходом на весь каталог.';
      if (!market_sources_ready($shownSources)) $err[]='Для всего каталога нужен полный импорт выбранных магазинов. Можно оставить «Только выбранные товары» и подключить новые товары WB отдельно.';
    }
    $iv = (int)($in['interval'] ?? 3); $patch['interval'] = in_array($iv, [1, 2, 3, 4, 6, 8, 12, 24], true) ? $iv : 3;
    foreach (['address' => 256, 'phone' => 40, 'manager' => 40, 'report_email' => 120] as $k => $max) {
      $v = trim(preg_replace('~\s+~u', ' ', (string)($in[$k] ?? '')));
      if (mb_strlen($v) > $max) $err[] = 'Слишком длинное значение: ' . ['address' => 'адрес', 'phone' => 'телефон', 'manager' => 'контактное лицо', 'report_email' => 'почта'][$k] . ' (до ' . $max . ' знаков).';
      $patch[$k] = $v;
    }
    $patch['seller_address_id'] = isset($in['seller_address_id']) ? trim(post_plain('seller_address_id')) : $saved['seller_address_id'];
    if ($patch['seller_address_id'] !== '' && !avito_valid_address_id($patch['seller_address_id'])) $err[] = 'Укажите числовой ID адреса из кабинета Авито.';
    if ($patch['address'] === '' && $patch['seller_address_id'] === '') $err[] = 'Укажите адрес или его ID из кабинета Авито.';
    if ($patch['report_email'] !== '' && !filter_var($patch['report_email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Почта для отчётов Авито указана неверно.';
    if ($patch['phone'] !== '' && strlen(preg_replace('~\D~', '', $patch['phone'])) < 10) $err[] = 'Телефон — с кодом города или оператора.';
    $pick = fn($k, $opts, $def) => isset($in[$k]) && in_array($in[$k], $opts, true) ? (string)$in[$k] : $def;
    $patch['contact_method'] = $pick('contact_method', ['По телефону и в сообщениях', 'По телефону', 'В сообщениях'], 'По телефону и в сообщениях');
    $patch['condition'] = $pick('condition', ['Новое', 'Б/у'], 'Новое');
    $patch['ad_type'] = $pick('ad_type', ['Товар приобретен на продажу', 'Товар от производителя'], 'Товар приобретен на продажу');
    $patch['availability'] = $pick('availability', ['auto', 'В наличии', 'Под заказ'], 'auto');
    $patch['no_wb'] = $pick('no_wb', ['skip', 'site', 'linked'], 'skip');
    $patch['rounding'] = (int)$pick('rounding', ['1', '10', '50', '100'], '1');
    $patch['listing_fee'] = $pick('listing_fee', ['', 'Package', 'PackageBBL', 'BBL'], '');
    $patch['title_mode'] = $pick('title_mode', ['name', 'name_sku', 'brand_name'], 'name');
    $patch['nds'] = $pick('nds', ['attr', '', 'Без НДС', '0', '5', '7', '10', '22'], 'attr');
    $patch['oem_source'] = 'auto';
    if (isset($in['parts_origin'])) $patch['parts_origin'] = $pick('parts_origin', ['', 'Аналог', 'Оригинал'], '');
    foreach (['country_attr', 'dim_weight', 'dim_length', 'dim_width', 'dim_height'] as $k) { $v = (string)($in[$k] ?? ''); $patch[$k] = $v === '' || in_array($v, $attrCodes, true) ? $v : ''; }
    $patch['delivery'] = array_values(array_intersect((array)($in['delivery'] ?? []), avito_delivery_options()));
    $c = trim((string)($in['country'] ?? ''));
    $patch['country'] = $c === '' ? '' : avito_country($c);
    if ($c !== '' && $patch['country'] === '') $err[] = 'Страны «' . $c . '» нет в справочнике Авито — выберите из подсказок.';
    try { $patch['discount'] = avito_discount_value($in['discount'] ?? '0') ?? 0; } catch (DomainException $e) { $err[] = $e->getMessage(); }
    $mp = trim(num_clean((string)($in['min_price'] ?? '')));
    if ($mp !== '' && (!ctype_digit($mp) || (int)$mp > 10000000)) $err[] = 'Минимальная цена — целое число рублей.';
    $patch['min_price'] = (int)$mp;
    foreach (['site_link', 'cars', 'dims', 'only_in_stock'] as $k) $patch[$k] = !empty($in[$k]);
    $bm = [];
    foreach ((array)($in['brand_map'] ?? []) as $site => $val) {
      $val = trim((string)$val); if ($val === '') continue;
      $ok = null; foreach (avito_ref('brands')['values'] ?? [] as $v) if (mb_strtolower($v) === mb_strtolower($val)) { $ok = $v; break; }
      if ($ok === null) $err[] = 'Бренда «' . $val . '» нет в справочнике Авито — выберите из подсказок.'; else $bm[(string)$site] = $ok;
    }
    $patch['brand_map'] = $bm;
    if (!$err) {
      $was = avito_settings();
      avito_settings_save($patch);
      avito_log('Настройки сохранены' . ($shownSources !== $savedSources ? ', изменены источники товаров' : '') . ($was['mode'] !== $patch['mode'] ? ': режим — ' . ($patch['mode'] === 'all' ? 'весь каталог' : 'выбранные товары') : '') . ($was['enabled'] !== $patch['enabled'] ? ', выгрузка ' . ($patch['enabled'] ? 'включена' : 'выключена') : '') . '.');
      $note = ''; $warn = false;
      $keysChanged = isset($patch['secret']) || $cid !== $was['client_id'];
      if ($keysChanged) {
        delete_avito_token();
        if (avito_configured()) { $r = avito_check(); $note .= $r['error'] ? ' Проверка: ' . $r['error'] : ' Ключи проверены — см. результаты подключения.'; $warn = (bool)$r['error']; }
      }
      if (!$avitoHold && avito_configured() && setting_raw('avito_profile') && !avito_profile_manual() && ($was['enabled'] !== $patch['enabled'] || (int)$was['interval'] !== $patch['interval'] || $was['mode'] !== $patch['mode'] || $was['report_email'] !== $patch['report_email'])) {
        try { avito_catalog_reset(); avito_profile_connect(false); $note .= ' Профиль Авито обновлён.'; } catch (Throwable $e) { $note .= ' Профиль Авито не обновился: ' . avito_human_error($e); $warn = true; }
      }
      flash(h('Настройки сохранены.' . $note), $warn ? 'warn' : 'ok');
      redirect('/admin/avito/settings');
    }
    if (isset($patch['secret'])) $err[] = 'Вставьте секретный ключ повторно после исправления ошибок.';
    $s = array_replace($s, $patch);
  }
  $check = avito_check_snapshot();
  $prof = setting_raw('avito_profile');
  $brandsUsed = q_all('SELECT b.name, COUNT(*) n FROM products p JOIN brands b ON b.id=p.brand_id WHERE p.published=1 GROUP BY b.id ORDER BY b.name COLLATE NOCASE');
  $noMatch = array_filter($brandsUsed, fn($b) => !avito_brand($b['name']));
  $owner = is_owner();
  $dis = $owner ? '' : ' disabled';
  $attrOpts = av_attr_options('Автоматически');
  $dimOpts = av_attr_options('Не передавать');

  a_head('Авито · Настройки', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Подключение, выбор магазинов и правила публикации</p></div>
    <?php if ($owner): ?><div class="a-head-btns"><button class="a-btn a-btn-primary" type="submit" form="av-settings">Сохранить</button></div><?php endif; ?></div>
  <?= av_tabs('/settings') ?>
  <?php foreach ($err as $e): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($e) ?></span></div><?php endforeach; ?>
  <?php if (!$owner): ?><div class="a-flash a-flash-warn"><?= a_icon('lock') ?><span>Настройки Авито меняет владелец. Вам доступен просмотр.</span></div><?php endif; ?>
  <nav class="av-subnav" aria-label="Блоки настроек">
    <?php foreach (['av-keys' => 'Подключение', 'av-sources' => 'Магазины', 'av-upload' => 'Выгрузка', 'av-price' => 'Цена', 'av-ad' => 'Объявление', 'av-text' => 'Название и описание', 'av-fields' => 'Поля карточки', 'av-delivery' => 'Доставка', 'av-brands' => 'Бренды' . ($noMatch ? ' · ' . count($noMatch) : ''), 'av-profile' => 'Профиль Авито'] as $id => $t): ?><a href="#<?= $id ?>"><?= h($t) ?></a><?php endforeach; ?>
    <?php if ($owner): ?><a href="#av-stock">Остатки</a><?php endif; ?>
  </nav>

  <form id="av-check" method="post" action="/admin/avito/act" hidden><?= csrf_field() ?><input type="hidden" name="act" value="check"><input type="hidden" name="back" value="/admin/avito/settings#av-keys"></form>

  <form id="av-settings" method="post" action="/admin/avito/settings" class="av-settings" data-avito-settings data-dirty-guard data-enc-form>
    <?= csrf_field() ?>
    <?php if (!$owner): ?><fieldset disabled><?php endif; ?>
    <section class="a-card" id="av-keys">
      <h2>Подключение</h2>
      <p class="a-muted">Версия сайта: <?= h(APP_VERSION) ?> · отчёты и статусы: API Авито v4</p>
      <?php if ($check): ?>
        <div class="av-check <?= $check['error'] ? 'is-err' : 'is-ok' ?>" role="status">
          <?= a_icon($check['error'] ? 'alert' : 'check-circle') ?>
          <div><b><?= $check['error'] ? (!empty($check['token']) ? 'Ключи работают — доступ нужно уточнить' : 'Есть проблема') : 'Ключи проверены' ?></b>
            <?php if ($check['account']): ?><p>Аккаунт Авито: <?= h($check['account']['name'] ?: 'без названия') ?> · № <?= h((string)$check['account']['id']) ?><?php if ($check['account']['profile_url']): ?> · <a href="<?= h($check['account']['profile_url']) ?>" target="_blank" rel="noopener">профиль на Авито</a><?php endif; ?></p><?php endif; ?>
            <?php if ($check['error']): ?><p><?= h($check['error']) ?></p><?php elseif (($check['profile_state'] ?? '') === 'available'): ?><p>Профиль автозагрузки доступен для чтения. Изменение профиля проверяется при подключении файла.</p><?php elseif (($check['profile_state'] ?? '') === 'missing'): ?><p>Профиль не найден. Попробуйте подключить файл; наличие тарифа этим ответом не подтверждено.</p><?php endif; ?>
            <?php if (!empty($check['diagnostics'])): ?><details><summary>Технические ответы API (не проверка тарифа)</summary><?php foreach ($check['diagnostics'] as $d): ?><p><b><?= h($d['name']) ?>:</b> <?= h($d['message']) ?></p><?php endforeach; ?></details><?php endif; ?>
            <p class="a-muted">Тариф не проверяется. Если API ограничен, подключите XML через кабинет Авито ниже.</p>
            <small>Проверено <?= h(av_when($check['checked_at'])) ?></small></div>
        </div>
      <?php endif; ?>
      <p class="a-muted">Ключи выдаёт Авито: кабинет → «Для профессионалов» → «API» (avito.ru/professionals/api). Секрет хранится зашифрованным и в форму не выводится.</p>
      <div class="a-grid2">
        <?= a_field('client_id', 'Идентификатор клиента (client_id)', $s['client_id'], ['attrs' => ' autocomplete="off" spellcheck="false" data-enc' . $dis]) ?>
        <?= a_field('client_secret', 'Секретный ключ (client_secret)', '', ['type' => 'password', 'placeholder' => $saved['secret'] ? 'Сохранён — введите новый, чтобы заменить' : 'Вставьте ключ', 'attrs' => ' autocomplete="new-password" spellcheck="false" data-enc' . $dis]) ?>
      </div>
      <?php if (!shop_id('avito') && (cfg('avito_client_id') || cfg('avito_client_secret'))): ?><p class="a-hint"><b>Внимание: используются ключи из app/config.php.</b> Они имеют приоритет над значениями формы. <?php if (!cfg('avito_client_id') || !cfg('avito_client_secret')): ?>В файле задан только один из двух ключей; проверьте, что оба ключа относятся к одному аккаунту.<?php else: ?>Если вы поменяли ключи в админке, они не заменят ключи из файла.<?php endif; ?></p><?php else: ?><p class="a-hint">Источник ключей: настройки админки.</p><?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-soft" type="submit" form="av-check"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('check-circle') ?><span>Проверить ключи</span></button> <button class="a-btn a-btn-ghost" type="submit" form="av-check" name="details" value="1"<?= avito_configured() ? '' : ' disabled' ?>>Диагностика API</button></div>
    </section>

    <section class="a-card" id="av-sources">
      <h2>Магазины для кабинета «<?= h(shop_list('avito')[shop_id('avito')]) ?>»</h2>
      <p class="a-muted">Если товар есть в нескольких магазинах, достаточно выбрать один из них. В файл попадёт одно объявление.</p>
      <fieldset data-shop-sources data-saved="<?= h(json_encode($savedSources)) ?>"<?= $dis ?>>
        <legend>Какие товары доступны для выгрузки</legend>
        <label class="av-chk"><input type="radio" name="source_mode" value="all"<?= $shownSources === null ? ' checked' : '' ?>>Все магазины, включая будущие, и товары без привязки</label>
        <label class="av-chk"><input type="radio" name="source_mode" value="selected"<?= $shownSources !== null ? ' checked' : '' ?>>Только выбранные источники</label>
        <fieldset data-source-list>
          <legend>Выберите хотя бы один источник</legend>
          <?php foreach ($sourceOptions as $id => $name): ?>
            <label class="av-chk"><input type="checkbox" name="source_shops[]" value="<?= h($id) ?>"<?= in_array($id, $shownSources ?? [], true) ? ' checked' : '' ?>><?= h($name) ?></label>
          <?php endforeach; ?>
        </fieldset>
        <?php if ($owner): ?>
          <label class="av-chk" data-source-confirm><input type="checkbox" name="confirm_source_change" value="1">Подтверждаю смену источников. Авито может снять прежние объявления и списать плату за новые.</label>
        <?php endif; ?>
      </fieldset>
      <p class="a-hint">Товары без привязки — карточки без активной связи с магазином по API. Способ добавления товаров в файл задаётся в разделе <a href="#av-upload">«Автопубликация»</a>.</p>
      <?php if ($owner): ?><a class="a-btn a-btn-soft" href="/admin/products/mp">Управлять магазинами</a><?php endif; ?>
    </section>

    <section class="a-card" id="av-upload">
      <h2>Автопубликация</h2>
      <?php if ($avitoHold): ?><p class="a-muted">Настройки автопубликации сохранены. Изменить режим и включить расписание можно после возобновления отправки.</p><fieldset disabled><?php endif; ?>
      <?= a_check('enabled', 'Включить расписание публикации', $s['enabled'], 'Для профиля через API управляет расписанием. Если ссылка добавлена через кабинет, включайте и выключайте расписание в самом Авито.') ?>
      <?= a_field('mode', 'Какие товары добавлять автоматически', $s['mode'] === 'all' ? 'all' : 'selected', ['type'=>'select','options'=>['selected'=>'Только выбранные товары','all'=>'Весь каталог из выбранных источников'],'attrs'=>$dis,'hint'=>'В файл автоматически попадают готовые товары из выбранных источников. Черновики, скрытые, исключённые товары и выключенные категории не добавляются. В выборочном режиме можно отдельно подключить новые товары WB. Смена источников может снять ранее отправленные позиции.']) ?>
      <?php if ($owner): ?>
        <input type="hidden" name="wb_policy_form" value="1">
        <?= a_check('new_wb','Автоматически добавлять новые товары Wildberries',!empty($s['new_wb_after']),'В режиме «Только выбранные товары» к вашему выбору добавятся готовые карточки, впервые созданные импортом WB после включения. Старые товары, восстановленные и переименованные карточки не добавляются. Нужна активная автозагрузка общего файла на Авито.') ?>
        <?php if (empty($saved['new_wb_after'])): ?><?= a_check('accept_new_wb','Подтверждаю возможную оплату новых объявлений WB',false,'Только для автоматического добавления новых товаров Wildberries.') ?><?php endif; ?>
      <?php endif; ?>
      <?= a_field('existing_policy','Обновление прежних записей XML',$s['existing_policy'],['type'=>'select','options'=>['manual'=>'Только при ручном обновлении','automatic'=>'Автоматически при пересборке XML'],'attrs'=>$dis,'hint'=>'При ручном режиме используйте выбор товаров или «Обновить общий XML». Автоматический режим передаёт цены и тексты сайта при следующей загрузке. Сохраните изменения из кабинета Авито в предпросмотре. Снятия и исключения действуют в обоих режимах.']) ?>
      <?php if ($owner && $saved['mode'] !== 'all'): ?><?= a_check('confirm_auto_catalog','Подтверждаю автоматическое добавление всех готовых товаров',false,'Размещение новых объявлений может быть платным. Нужно только при переходе на весь каталог.') ?><?php endif; ?>
      <?php if ($owner): ?>
      <?= a_check('auto_trigger', 'Запрашивать загрузку сразу после появления готовых товаров', $s['auto_trigger'], 'Планировщик отправляет запрос не чаще раза в час. Авито обрабатывает весь файл профиля, включая другие источники, и может списать плату сверх лимита расписания.') ?>
      <?php endif; ?>
      <?php if ($avitoHold): ?></fieldset><?php endif; ?>
      <p class="a-muted">Ручной выбор товара или категории больше не отключает режим всего каталога. Изменить режим можно здесь.</p>
      <?php $cronLast=setting_raw('avito_cron_last'); $feedLast=setting_raw('avito_feed'); ?>
      <p class="a-muted">Последняя сборка XML: <?= h(av_when($feedLast['at']??null)) ?> · товаров: <?= isset($feedLast['count'])?(int)$feedLast['count']:'—' ?>. Последний запуск планировщика сайта: <?= h(av_when($cronLast['finished'] ?? $cronLast['started'] ?? null)) ?>.</p>
      <?php if (!empty($cronLast['errors'])): ?><div class="a-flash a-flash-warn"><?= h(implode(' · ', $cronLast['errors'])) ?></div><?php endif; ?>
      <?php if (!$cronLast || strtotime((string)($cronLast['finished'] ?? $cronLast['started'] ?? '')) < time()-7200): ?><p class="a-hint">Планировщик сайта не отмечался последние 2 часа. Проверьте ежечасный запуск app/jobs/avito.php или защищённого /cron на хостинге. Авито также забирает XML самостоятельно по своему расписанию.</p><?php endif; ?>
      <div class="a-grid2">
        <?= a_field('interval', 'Как часто Авито забирает файл', (string)$s['interval'], ['type' => 'select', 'options' => [1 => 'Каждый час', 2 => 'Раз в 2 часа', 3 => 'Раз в 3 часа', 4 => 'Раз в 4 часа', 6 => 'Раз в 6 часов', 8 => 'Раз в 8 часов', 12 => 'Раз в 12 часов', 24 => 'Раз в сутки'], 'hint' => 'Авито разрешает не чаще раза в час.', 'attrs' => $dis]) ?>
        <?= a_field('report_email', 'Почта для отчётов Авито', $s['report_email'], ['type' => 'email', 'optional' => true, 'hint' => 'Авито присылает сюда отчёт о каждой загрузке.', 'attrs' => $dis]) ?>
      </div>
      <?= a_check('only_in_stock', 'Только товары «В наличии»', $s['only_in_stock'], 'Товары «Под заказ» и «По запросу» не выгружаются, а опубликованные снимаются.') ?>
    </section>

    <section class="a-card" id="av-price" data-avito-price-demo data-rounding="<?= (int)$s['rounding'] ?>">
      <h2>Цена на Авито</h2>
      <p class="a-muted">Основная цена берётся с Wildberries. Скидка товара важнее скидки категории, а скидка категории важнее общей. Своя цена передаётся без скидки и округления.</p>
      <div class="a-grid2">
        <?= a_field('discount', 'Общая скидка, %', av_pct($s['discount']), ['type' => 'number', 'attrs' => ' min="0" max="90" step="any" inputmode="decimal" data-avito-demo' . $dis]) ?>
        <?= a_field('rounding', 'Округлять цену вниз до', (string)$s['rounding'], ['type' => 'select', 'options' => ['1' => '1 ₽', '10' => '10 ₽', '50' => '50 ₽', '100' => '100 ₽'], 'attrs' => ' data-avito-demo' . $dis]) ?>
        <?= a_field('no_wb', 'Если у товара нет цены WB', $s['no_wb'], [
          'type' => 'select', 'options' => ['skip' => 'Не выгружать товар', 'site' => 'Взять цену сайта', 'linked' => 'Ozon → Яндекс Маркет'],
          'attrs' => ' aria-describedby="av-price-sources"' . $dis,
          'hint' => '<span id="av-price-sources">При выборе площадок сначала проверяем Ozon, затем Яндекс Маркет. Нужна цена по ID товара в выбранном магазине, полученная через API за последние 24 часа. Архивные цены пропускаем.</span>',
        ]) ?>
        <?= a_field('min_price', 'Не выгружать дешевле, ₽', $s['min_price'] ? (string)$s['min_price'] : '', ['optional' => true, 'placeholder' => 'Без ограничения', 'attrs' => ' inputmode="numeric"' . $dis]) ?>
      </div>
      <p class="av-demo" data-avito-demo-out aria-live="polite"></p>
    </section>

    <section class="a-card" id="av-ad">
      <h2>Объявление</h2>
      <p class="a-muted">Обязательные поля Авито, которых нет в карточке товара. Одинаковые для всех объявлений.</p>
      <div class="a-grid2">
        <?= a_field('address', 'Адрес', $s['address'], ['hint' => 'Город, улица, дом и помещение. Используется, если не указан ID.', 'attrs' => $dis]) ?>
        <?= a_field('seller_address_id', 'ID адреса в Авито', $s['seller_address_id'], ['optional' => true, 'hint' => 'Если Авито меняет помещение на квартиру, проверьте адрес в «Профиль и настройки → Адреса → Адреса для объявлений». Вставьте его ID. В XML попадёт только ID.', 'attrs' => $dis.' inputmode="numeric" maxlength="20"']) ?>
      </div>
      <div class="a-grid2">
        <?= a_field('phone', 'Телефон в объявлении', $s['phone'], ['type' => 'tel', 'attrs' => $dis]) ?>
        <?= a_field('manager', 'Контактное лицо', $s['manager'], ['optional' => true, 'placeholder' => 'Например, Михаил', 'attrs' => $dis]) ?>
        <?= a_field('contact_method', 'Способ связи', $s['contact_method'], ['type' => 'select', 'options' => array_combine($o = ['По телефону и в сообщениях', 'По телефону', 'В сообщениях'], $o), 'attrs' => $dis]) ?>
        <?= a_field('condition', 'Состояние товара', $s['condition'], ['type' => 'select', 'options' => ['Новое' => 'Новое', 'Б/у' => 'Б/у'], 'attrs' => $dis]) ?>
        <?= a_field('ad_type', 'Вид объявления', $s['ad_type'], ['type' => 'select', 'options' => ['Товар приобретен на продажу' => 'Товар куплен для продажи', 'Товар от производителя' => 'Товар от производителя'], 'attrs' => $dis]) ?>
        <?= a_field('availability', 'Доступность', $s['availability'], ['type' => 'select', 'options' => ['auto' => 'По наличию в карточке', 'В наличии' => 'Всегда «В наличии»', 'Под заказ' => 'Всегда «Под заказ»'], 'attrs' => $dis]) ?>
        <?= a_field('listing_fee', 'Оплата размещения', $s['listing_fee'], ['type' => 'select', 'options' => ['' => 'Как настроено в кабинете Авито', 'Package' => 'Только из пакета размещений', 'PackageBBL' => 'Из пакета, а если закончится — разово с кошелька', 'BBL' => 'Только разово с кошелька, на 30 дней'], 'hint' => 'Если не уверены — оставьте «Как настроено в кабинете Авито».', 'attrs' => $dis]) ?>
      </div>
    </section>

    <section class="a-card" id="av-text">
      <h2>Название и описание</h2>
      <?= a_field('title_mode', 'Название объявления', $s['title_mode'], ['type' => 'select', 'options' => ['name' => 'Название товара', 'name_sku' => 'Название товара + артикул', 'brand_name' => 'Бренд + название товара'], 'hint' => 'Сначала используем название Wildberries, затем Ozon и карточки сайта. Для заголовка Авито оставляем до 50 знаков, полное название детали включаем в описание. Ручной заголовок сохраняется.', 'attrs' => $dis]) ?>
      <p class="a-muted">В описании указаны назначение детали, особенности подбора и подтверждённые сведения о совместимости, комплектации и размерах. В первую очередь используются сведения WB, при их отсутствии — Ozon. Рекламу, контакты и списки аналогов сайт не переносит. Артикул сайта указан отдельной строкой. Его можно скопировать вместе с исходными разделителями. Только в поле «Номер» знаки /, + и точка заменяются дефисом. Исходное описание сайта не меняется. Проверьте результат в «Проверке каталога».</p>
    </section>

    <section class="a-card" id="av-fields">
      <h2>Поля карточки → поля Авито</h2>
      <p class="a-muted">«Номер» берём из внутреннего артикула сайта. В «Номер оригинала» передаём один OEM для аналога. Подтверждённые номера перечисляем в описании через запятую.</p>
      <div class="a-grid2">
        <?= a_field('parts_origin', 'Происхождение новых запчастей', $s['parts_origin'], ['type'=>'select', 'options'=>[''=>'Только по данным товара', 'Аналог'=>'Аналог', 'Оригинал'=>'Оригинал'], 'hint'=>'Для всех новых запчастей этого кабинета без указанного происхождения. Если в магазине и оригиналы, и аналоги, выберите «Только по данным товара».', 'attrs'=>$dis]) ?>
        <?= a_field('country_attr', 'Страна происхождения', $s['country_attr'], ['type' => 'select', 'options' => $attrOpts, 'hint' => 'Автоматически — из «Страна производства» или «Страна происхождения».', 'attrs' => $dis]) ?>
        <?= a_field('country', 'Страна, если в карточке не указана', $s['country'], ['optional' => true, 'placeholder' => 'Не указывать', 'attrs' => ' list="av-countries"' . $dis]) ?>
        <?= a_field('nds', 'Ставка НДС', $s['nds'], ['type' => 'select', 'options' => ['attr' => 'Из характеристики «Ставка НДС»', '' => 'Не передавать', 'Без НДС' => 'Без НДС', '0' => '0 %', '5' => '5 %', '7' => '7 %', '10' => '10 %', '22' => '22 %'], 'attrs' => $dis]) ?>
      </div>
      <datalist id="av-countries"><?php foreach (avito_ref('countries')['values'] ?? [] as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>
      <table class="a-table a-table-compact av-map"><thead><tr><th>В карточке сайта</th><th>На Авито</th></tr></thead><tbody>
        <tr><td>Название</td><td>Название объявления (Title)</td></tr>
        <tr><td>Название, артикул, назначение и характеристики</td><td>Описание (Description)</td></tr>
        <tr><td>Бренд</td><td>Производитель (Brand) — по справочнику Авито, см. «Бренды»</td></tr>
        <tr><td>Внутренний артикул</td><td>Номер (OEM) · до 50 знаков, латиница, цифры и дефис</td></tr>
        <tr><td>OEM из карточки запчасти</td><td>Номер оригинала (OriginalOEM) · для аналога</td></tr>
        <tr><td>Наличие</td><td>Доступность (Availability)</td></tr>
        <tr><td>Категория</td><td>Раздел Авито — вкладка «Категории»</td></tr>
        <tr><td>К каким машинам подходит</td><td>Совместимые автомобили (CompatibleCars), если поле поддерживается разделом; без списка марок в описании</td></tr>
        <tr><td>Фото</td><td>До 10 фото ссылками с сайта (Images)</td></tr>
      </tbody></table>
      <?= a_check('cars', 'Передавать совместимые автомобили', $s['cars'], 'По справочнику автокаталога Авито: марка, модель, поколение. До 20 машин в объявлении.') ?>
      <p class="a-hint">Только конкретные модели и поколения из карточки. Совместимость, выведенная из поисковых текстов, и неизвестные поколения не добавляются.</p>
    </section>

    <section class="a-card" id="av-delivery">
      <h2>Доставка</h2>
      <fieldset class="av-fieldset"<?= $dis ?>><legend class="a-lbl">Способы доставки Авито</legend>
        <div class="av-checks av-checks-grid"><?php foreach (avito_delivery_options() as $o): ?><label class="av-chk"><input type="checkbox" name="delivery[]" value="<?= h($o) ?>"<?= in_array($o, $s['delivery'], true) ? ' checked' : '' ?>> <?= h(str_replace('партнер', 'партнёр', $o)) ?></label><?php endforeach; ?></div>
        <p class="a-hint">Ничего не отмечено — поле не передаётся, действуют настройки доставки в кабинете Авито.</p>
      </fieldset>
      <?= a_check('dims', 'Передавать вес и габариты упаковки', $s['dims'], 'Нужны Авито Доставке. Вес — в килограммах, размеры — в сантиметрах (Авито принимает целые, дробные округляются вверх).') ?>
      <div class="a-grid2">
        <?= a_field('dim_weight', 'Вес, кг — из характеристики', $s['dim_weight'], ['type' => 'select', 'options' => $dimOpts, 'attrs' => $dis]) ?>
        <?= a_field('dim_length', 'Длина, см', $s['dim_length'], ['type' => 'select', 'options' => $dimOpts, 'attrs' => $dis]) ?>
        <?= a_field('dim_width', 'Ширина, см', $s['dim_width'], ['type' => 'select', 'options' => $dimOpts, 'attrs' => $dis]) ?>
        <?= a_field('dim_height', 'Высота, см', $s['dim_height'], ['type' => 'select', 'options' => $dimOpts, 'attrs' => $dis]) ?>
      </div>
    </section>

    <section class="a-card" id="av-brands">
      <h2>Бренды</h2>
      <p class="a-muted">Для новых запчастей Авито требует производителя из своего справочника. Совпадения находятся сами. Если бренда нет — впишите похожее значение из подсказок.</p>
      <?php if ($noMatch): ?><p class="a-err">Без сопоставления: <?= h(implode(', ', array_column($noMatch, 'name'))) ?> — эти товары не выгружаются.</p><?php endif; ?>
      <div class="av-brands">
      <?php foreach ($brandsUsed as $b): $auto = avito_brand($b['name']); $mapped = $s['brand_map'][$b['name']] ?? ''; $lid = 'avb-' . substr(md5($b['name']), 0, 10); ?>
        <div class="av-brand<?= !$auto && !$mapped ? ' is-err' : '' ?>"><span><b><?= h($b['name']) ?></b><small><?= av_n((int)$b['n'], 'товар', 'товара', 'товаров') ?></small></span>
          <input name="brand_map[<?= h($b['name']) ?>]" value="<?= h($mapped) ?>" placeholder="<?= h($auto ?: 'Укажите бренд') ?>" aria-label="Бренд Авито для <?= h($b['name']) ?>" list="<?= $lid ?>"<?= $dis ?>>
          <datalist id="<?= $lid ?>"><?php foreach (avito_brand_suggest($b['name']) as $v): ?><option value="<?= h($v) ?>"><?php endforeach; ?></datalist></div>
      <?php endforeach; ?>
      </div>
    </section>

    <section class="a-card">
      <h2>Карточка на сайте</h2>
      <?= a_check('site_link', 'Ставить ссылку на объявление в карточку сайта', $s['site_link'], 'Когда объявление опубликовано, на сайте у товара появится кнопка «Авито». Ссылку, вставленную вручную, не меняем.') ?>
    </section>
    <?php if (!$owner): ?></fieldset><?php endif; ?>
    <?php if ($owner): ?><div class="av-save"><button class="a-btn a-btn-primary" type="submit">Сохранить настройки</button></div><?php endif; ?>
  </form>

  <?php if ($owner): ?>
    <form class="a-card" id="av-stock" method="post" action="/admin/avito/act">
      <?= csrf_field() ?><input type="hidden" name="act" value="stock_review"><input type="hidden" name="back" value="/admin/avito/settings#av-stock">
      <h2>Остатки на Авито</h2>
      <?php if (!empty($stockReport['rows'])): $sc=$stockReport['counts']; ?>
        <p><strong>«Несколько штук в наличии»</strong> · активных объявлений <?= count($stockReport['rows']) ?></p>
        <p><a href="/admin/avito?multiple=on#av-find">Включено <b><?= $sc['on'] ?></b></a> (без ограничения <?= $sc['unlimited'] ?>) · <a href="/admin/avito?multiple=off#av-find">выключено <b><?= $sc['off'] ?></b></a> · <a href="/admin/avito?multiple=missing#av-find">Авито не сообщило <b><?= $sc['missing'] ?></b></a><?php if ($sc['pending']): ?> · ждут проверки <b><?= $sc['pending'] ?></b><?php endif; ?></p>
        <?php if ($sc['out']): ?><p><a href="/admin/avito?multiple=out#av-find">Товар закончился · <b><?= $sc['out'] ?></b></a>. Сверьте остатки в таблице.</p><?php endif; ?>
        <div class="av-btns">
          <a class="a-btn a-btn-soft" download href="/admin/avito/settings?stock_report=1&amp;format=xlsx">Скачать остатки по артикулам</a>
          <a class="a-btn a-btn-ghost" href="https://www.avito.ru/profile" target="_blank" rel="noopener noreferrer">Открыть кабинет Авито</a>
        </div>
        <p class="a-hint">Новые объявления проверяются автоматически. Даты проверки есть в таблице.</p>
      <?php else: ?><p class="a-muted">После публикации здесь появится сводка по активным объявлениям.</p><?php endif; ?>
      <p class="a-hint">Чтобы задать один остаток для группы, откройте <a href="/admin/avito?st=active#av-find">объявления</a>, выберите товары и нажмите «Действия» → «Установить остаток». Без количества отметку можно включить в редакторе Авито.</p>
      <h3 class="av-btns">Проверить отдельные товары</h3>
      <?= a_field('stock_rows','Артикулы сайта','',['type'=>'textarea','rows'=>3,'required'=>true,'attrs'=>' maxlength="8192"','hint'=>'До 10 артикулов, каждый с новой строки.'.($avitoHold?'':' Для изменения добавьте вторую колонку из Excel с фактическим количеством от 1 до 999999. Изменения потребуют подтверждения.')]) ?>
      <button class="a-btn a-btn-soft">Проверить остатки</button>
    </form>
  <?php endif; ?>
  <section class="a-card" id="av-profile">
    <h2>Подключение источника в Авито</h2>
    <p>Один раз подключите ссылку ниже в аккаунте Авито. Без этого отправка не работает. Если подключаете вручную, включите расписание непосредственно в кабинете.</p>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="verify_source"><input type="hidden" name="back" value="/admin/avito/settings#av-profile"><button class="a-btn a-btn-soft" <?= avito_configured()?'':'disabled' ?>>Проверить ссылку и расписание в Авито</button></form>
    <?php if (!$avitoHold): ?>
    <p>Адрес файла с товарами для Авито:</p>
    <p class="av-url"><code><?= h(avito_feed_url()) ?></code> <button type="button" class="a-btn a-btn-ghost a-btn-sm" data-copy="<?= h(avito_feed_url()) ?>" data-copy-msg="Адрес файла скопирован"><?= a_icon('copy') ?><span>Скопировать</span></button> <a class="a-btn a-btn-ghost a-btn-sm" href="/admin/avito/feed" target="_blank" rel="noopener">Открыть файл</a></p>
    <p class="a-hint">Ссылка на XML работает независимо от проверки тарифа и доступа к API. Добавьте нужные товары через раздел «Объявления». Выборочная выгрузка сохраняет ранее добавленные позиции.</p>
    <div class="av-btns"><a class="a-btn a-btn-primary" href="https://www.avito.ru/autoload/settings" target="_blank" rel="noopener">Открыть автозагрузку Авито</a> <a class="a-btn a-btn-ghost" href="/admin/avito/feed?download=1">Скачать общий XML</a></div>
    <?php else: ?><p class="a-hint">Ссылка на XML и подключение автозагрузки станут доступны после возобновления отправки.</p><?php endif; ?>
    <?php if ($prof && avito_profile_manual()): ?><p class="a-muted">Ссылка отмечена как подключённая — <?= h(av_when($prof['at'])) ?>. Расписание меняется в Авито. Статусы поступают только при доступном API v4.</p><?php elseif ($prof): ?><p class="a-muted">Подключён через API <?= h(av_when($prof['at'])) ?> · на момент подключения выгрузка была <?= $prof['enabled'] ? 'включена' : 'выключена' ?> · файлов в профиле: <?= (int)$prof['feeds'] ?></p><?php endif; ?>
    <?php if ($owner && !$avitoHold): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="manual_connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <label class="av-chk"><input type="checkbox" name="confirmed" value="1" required> Я добавил эту ссылку в автозагрузку своего аккаунта Авито и проверил настройки размещения.</label>
      <div class="av-btns"><button class="a-btn a-btn-soft" type="submit">Ссылка добавлена, сохранить</button></div>
    </form><?php endif; ?>
    <?php if ($owner && !$avitoHold): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <?php if (!$prof || avito_profile_manual()): ?><label class="av-chk"><input type="checkbox" name="agree" value="1"><span>Принимаю <a href="https://support.avito.ru/articles/203867776" target="_blank" rel="noopener">правила автозагрузки Авито</a> при первом создании профиля.</span></label><?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= $prof && !avito_profile_manual() ? 'Сохранить расписание в Авито' : 'Подключить ссылку через API' ?></button></div>
      <p class="a-hint">Другие файлы в профиле Авито сохраняются. Расписание, включение выгрузки и почта для отчётов берутся из настроек выше.</p>
    </form>
    <?php endif; ?>
  </section>
  <?php
  a_foot();
  return;
}

if ($sub === 'source-data') {
  $id = (int)($a[2] ?? 0);
  $market = (string)($a[3] ?? '');
  if (!is_owner() || $id < 1 || !in_array($market, ['wb', 'ozon', 'ymarket'], true)) {
    http_response_code(404);
    exit;
  }
  $sections = mp_product_payloads($id, $market)[$market] ?? [];
  if (!$sections) { http_response_code(404); exit; }
  while (ob_get_level()) ob_end_clean();
  private_headers();
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="product-' . $id . '-' . $market . '.json"');
  echo json_encode($sections, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

/* ================= категории ================= */
if ($sub === 'categories') {
  $leaves = avito_leaves();
  $rules = avito_cat_rules();
  $cats = av_alpha(categories_all(false));
  if (a_require_post()) {
    if (!is_owner()) { flash('Сопоставление категорий меняет владелец.', 'err'); redirect('/admin/avito/categories'); }
    $save = []; $errs = [];
    foreach ($cats as $id => $c) {
      if (!isset($_POST['cat'][$id])) { $save[$id]=$rules[$id]; continue; }
      $in = (array)($_POST['cat'][$id] ?? []);
      $leaf = (string)($in['leaf'] ?? '');
      $r = ['leaf' => isset($leaves[$leaf]) ? $leaf : null, 'choose' => [], 'off' => empty($in['on']) || $leaf === '', 'discount' => null, 'guess' => false];
      if ($r['leaf']) foreach ($leaves[$leaf]['choose'] as $f) {
        $v = (string)($in['choose'][$f['tag']] ?? '');
        if ($v !== '' && in_array($v, $f['values'], true)) $r['choose'][$f['tag']] = $v;
        elseif (!$r['off']) $errs[] = '«' . $c['name'] . '»: выберите «' . $f['label'] . '».';
      }
      try { $r['discount'] = avito_discount_value($in['discount'] ?? ''); } catch (DomainException $e) { $errs[] = '«' . $c['name'] . '»: ' . $e->getMessage(); }
      if ($r['leaf'] === $rules[$id]['leaf']) { $r['field_map']=$rules[$id]['field_map']??[]; $r['field_fixed']=$rules[$id]['field_fixed']??[]; }
      $save[$id] = $r;
    }
    setting_save('avito_cats', $save);
    avito_touch();
    avito_log('Сопоставление категорий сохранено.');
    flash($errs ? h('Сохранено, но проверьте: ' . implode(' ', array_slice($errs, 0, 5))) : 'Сопоставление категорий сохранено.', $errs ? 'warn' : 'ok');
    redirect('/admin/avito/categories');
  }
  $cnt = []; foreach (q_all('SELECT category_id, COUNT(*) n FROM products WHERE published=1 GROUP BY category_id') as $r) $cnt[(int)$r['category_id']] = (int)$r['n'];
  $saved = setting_raw('avito_cats') !== null;
  $onCats = 0; $onGoods = 0; foreach ($cats as $id => $c) if (!$rules[$id]['off'] && $rules[$id]['leaf']) { $onCats++; $onGoods += $cnt[$id] ?? 0; }
  $apiTree = setting_raw('avito_parts_tree') ?: [];
  $storedSchemas = (array)setting_raw('avito_field_schemas');
  $leafOpts = av_alpha(array_map(fn($l) => ['name' => $l['path'], 'slug' => $l['slug']], $leaves));
  a_head('Авито · Категории', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Категории сайта → разделы Авито «Запчасти и аксессуары»</p></div>
    <?php if (is_owner()): ?><div class="a-head-btns"><button class="a-btn a-btn-primary" type="submit" form="av-cats">Сохранить</button></div><?php endif; ?></div>
  <?= av_tabs('/categories') ?>
  <?php if(is_owner()):?><form class="a-card" method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="refresh_schema"><input type="hidden" name="back" value="/admin/avito/categories"><h2>Поля и требования Авито</h2><p class="a-muted">Загрузите актуальные поля всех поддерживаемых разделов. При ошибке API предыдущая схема сохраняется.</p><button class="a-btn a-btn-primary">Обновить поля из API</button></form><details class="a-card"><summary>Добавить новый раздел Авито</summary><?php endif; ?>
  <?php if (is_owner()): ?>
    <form class="a-card" method="post" action="/admin/avito/act">
      <?= csrf_field() ?>
      <input type="hidden" name="back" value="/admin/avito/categories">
      <h2>Разделы из справочника Авито</h2>
      <p class="a-muted"><?= $apiTree ? 'Получено ' . count($apiTree['leaves']) . ' разделов · ' . h(av_when($apiTree['at'])) : 'Загрузите дерево категорий для поиска новых разделов.' ?></p>
      <button class="a-btn a-btn-soft" name="act" value="refresh_tree" formnovalidate>Обновить дерево запчастей</button>
      <label class="a-lbl" for="av-new-leaf">Добавить раздел по идентификатору API</label>
      <input id="av-new-leaf" name="slug" list="av-category-tree" required>
      <datalist id="av-category-tree">
        <?php foreach (($apiTree['leaves'] ?? []) as $slug => $path): if (isset($leaves[$slug])) continue; ?>
          <option value="<?= h($slug) ?>"><?= h($path) ?></option>
        <?php endforeach; ?>
      </datalist>
      <button class="a-btn a-btn-primary" name="act" value="add_leaf">Получить поля и добавить</button>
    </form>
  <?php endif; ?>
  <?php if (!$saved): ?><div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span>Разделы подобраны по названиям категорий автоматически. Проверьте их и нажмите «Сохранить».</span></div><?php endif; ?>
  <form id="av-cats" method="post" action="/admin/avito/categories" data-avito-cats data-dirty-guard>
    <?= csrf_field() ?>
    <div class="a-card av-cats-card">
      <div class="av-cats-tools">
        <label class="a-search"><?= a_icon('search') ?><input type="search" placeholder="Найти категорию" aria-label="Найти категорию" data-avito-cat-q></label>
        <label class="av-chk"><input type="checkbox" data-avito-cat-empty> Показать категории без товаров</label>
        <p class="a-muted" data-avito-cat-sum>Выгружаются <?= av_n($onCats, 'категория', 'категории', 'категорий') ?> · <?= av_n($onGoods, 'товар', 'товара', 'товаров') ?></p>
      </div>
      <div class="av-cat av-cat-head" aria-hidden="true"><span>Категория на сайте</span><span>Раздел Авито</span><span>Уточнение раздела</span><span>Скидка, %</span><span>Выгружать</span></div>
      <ul class="av-cats">
        <?php foreach ($cats as $id => $c): $r = $rules[$id]; $n = $cnt[$id] ?? 0; $on = !$r['off'] && $r['leaf']; ?>
        <li class="av-cat<?= $n ? '' : ' is-empty' ?><?= $on ? '' : ' is-off' ?>" data-avito-cat data-name="<?= h(mb_strtolower($c['name'])) ?>" data-n="<?= $n ?>"<?= $n ? '' : ' hidden' ?>>
          <div class="av-cat-name"><b><?= h($c['name']) ?></b><?php if($r['leaf']):?><a href="/admin/avito/fields/<?= (int)$id ?>">Поля категории</a><?php endif;?><small><?= av_n($n, 'товар', 'товара', 'товаров') ?><?php if ($r['leaf']): ?> · <?= !empty($storedSchemas[$r['leaf']]['at']) ? 'схема ' . h(av_when($storedSchemas[$r['leaf']]['at'])) : 'схема не загружена' ?><?php endif; ?><?= !$c['published'] ? ' · скрыта на сайте' : '' ?></small><?php if (!$r['leaf'] && ($note = avito_cat_note($c['name']))): ?><small class="av-cat-note"><?= h($note) ?></small><?php endif; ?></div>
          <label class="av-cat-f"><span class="av-cat-l">Раздел Авито</span><select name="cat[<?= $id ?>][leaf]" data-avito-leaf>
            <option value="">— не выбран —</option>
            <?php foreach ($leafOpts as $slug => $l): ?><option value="<?= h($slug) ?>"<?= $r['leaf'] === $slug ? ' selected' : '' ?>><?= h($l['name']) ?></option><?php endforeach; ?>
          </select></label>
          <div class="av-cat-f av-cat-choose">
            <span class="av-cat-none" data-avito-none<?= $r['leaf'] && $leaves[$r['leaf']]['choose'] ? ' hidden' : '' ?>>Не требуется</span>
            <?php foreach ($leaves as $slug => $l): foreach ($l['choose'] as $f): $vis = $r['leaf'] === $slug; ?>
              <label data-avito-for="<?= h($slug) ?>"<?= $vis ? '' : ' hidden' ?>><span class="av-cat-l"><?= h($f['label']) ?></span><select name="cat[<?= $id ?>][choose][<?= h($f['tag']) ?>]" aria-label="<?= h($f['label']) ?>"<?= $vis ? '' : ' disabled' ?>>
                <option value="">Выберите</option>
                <?php foreach (av_alpha($f['values']) as $v): ?><option<?= ($r['choose'][$f['tag']] ?? '') === $v && $vis ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
              </select></label>
            <?php endforeach; endforeach; ?>
          </div>
          <label class="av-cat-f av-cat-disc"><span class="av-cat-l">Скидка, %</span><input name="cat[<?= $id ?>][discount]" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $r['discount'] !== null ? h(av_pct($r['discount'])) : '' ?>" placeholder="общая"></label>
          <label class="a-switch a-switch-sm av-cat-on"><input type="checkbox" name="cat[<?= $id ?>][on]" value="1"<?= $on ? ' checked' : '' ?> data-avito-on><span class="a-sw" aria-hidden="true"></span><span class="av-cat-l">Выгружать</span></label>
        </li>
        <?php endforeach; ?>
      </ul>
      <p class="a-muted av-cats-empty" data-avito-cat-nothing hidden>Ничего не нашли.</p>
    </div>
    <?php if (is_owner()): ?><div class="av-save"><button class="a-btn a-btn-primary" type="submit">Сохранить</button></div><?php endif; ?>
  </form>
  <?php
  a_foot();
  return;
}

/* Настройка соответствий полей конкретной категории. */
if ($sub === 'fields') {
  $id=(int)($a[2]??0);$cats=categories_all(false);$rules=avito_cat_rules();$r=$rules[$id]??null;
  if (!$r || !$r['leaf']) { flash('Сначала сопоставьте категорию с разделом Авито.','err');redirect('/admin/avito/categories'); }
  $fields=avito_schema_fields((string)$r['leaf']);
  $numberTags=avito_schema_number_tags($fields);
  $automatic=['Title'=>'Название объявления','Originality'=>'Происхождение из карточки или настроек кабинета'];
  if ($numberTags['number']) $automatic[$numberTags['number']]='Внутренний артикул сайта';
  if ($numberTags['original']) $automatic[$numberTags['original']]='OEM оригинала для аналога';
  foreach (avito_schema_classification_tags($fields) as $tag=>$kind) $automatic[$tag]='Коды товара · Wildberries, затем другие источники';
  if (a_require_post()) {
    if (!is_owner()) { flash('Изменять поля может владелец.','err');redirect('/admin/avito/categories'); }
    $map=[];$fixed=[];$codes=array_column(attributes_all(),'code');
    foreach($fields as $f) { if(!avito_schema_scalar_rule($f))continue;$tag=$f['tag'];if(isset($automatic[$tag]))continue;$code=(string)($_POST['map'][$tag]??'');if(in_array($code,$codes,true))$map[$tag]=$code; $v=trim((string)($_POST['fixed'][$tag]??''));$opts=array_map('strval',array_column((array)(avito_schema_scalar_rule($f)['values']??[]),'value'));if(!$code && $v!=='' && in_array($v,$opts,true) && avito_category_fixed_allowed($f))$fixed[$tag]=$v; }
    $saved=(array)(setting_raw('avito_cats')?:[]);$r['field_map']=$map;$r['field_fixed']=$fixed;$saved[$id]=$r;setting_save('avito_cats',$saved);avito_touch();flash('Соответствия сохранены.');redirect('/admin/avito/fields/'.$id);
  }
  a_head('Авито · Поля категории','/avito'); ?>
  <div class="a-page-head"><div><h1><?= h($cats[$id]['name']) ?> · поля Авито</h1><p class="a-muted">Раздел: <?= h($r['leaf']) ?></p></div><a class="a-btn a-btn-soft" href="/admin/avito/categories">Назад к категориям</a></div><?= av_tabs('/categories') ?>
  <section class="a-card"><p>Поля получены из API Авито. Номера и коды заполняются автоматически. Для остальных характеристик можно выбрать источник из каталога.</p>
  <?php if(!$fields):?><p>Схема ещё не получена. Нажмите «Обновить поля из API» в категориях.</p><?php else: ?>
  <form method="post"><?= csrf_field() ?><table class="a-table a-table-compact"><thead><tr><th>Поле Авито</th><th>Источник из каталога</th></tr></thead><tbody><?php foreach($fields as $f):$rule=avito_schema_scalar_rule($f);if(!$rule)continue;$tag=$f['tag'];?><tr><td><?= h($f['label']??$tag) ?> <small><?= h($tag) ?><?= !empty($rule['required'])?' · обязательно':'' ?></small></td><td><?php if(isset($automatic[$tag])): ?><?= h($automatic[$tag]) ?><?php else: ?><select name="map[<?= h($tag) ?>]"<?= is_owner()?'':' disabled' ?>><?php foreach(av_attr_options('Автоматически') as $code=>$name):?><option value="<?= h($code) ?>"<?= ($r['field_map'][$tag]??'')===$code?' selected':'' ?>><?= h($name) ?></option><?php endforeach;?></select><?php if(avito_category_fixed_allowed($f)&&!empty($rule['values'])):?><select name="fixed[<?= h($tag) ?>]"<?= is_owner()?'':' disabled' ?>><option value="">Без общего значения</option><?php foreach($rule['values'] as $v):$val=(string)($v['value']??'');if($val==='')continue;?><option value="<?= h($val) ?>"<?= ($r['field_fixed'][$tag]??'')===$val?' selected':'' ?>><?= h($val) ?></option><?php endforeach;?></select><?php endif;endif;?></td></tr><?php endforeach;?></tbody></table><?php if(is_owner()):?><button class="a-btn a-btn-primary">Сохранить</button><?php endif;?></form><?php endif;?></section><?php a_foot();return;
}

/* ================= история ================= */
if ($sub === 'history') {
  if (a_require_post() && ($_POST['act'] ?? '') === 'uploads') {
    try { avito_uploads_fetch(); flash('История загрузок с Авито обновлена.'); } catch (Throwable $e) { flash(h(avito_human_error($e)), 'err'); }
    redirect('/admin/avito/history');
  }
  $runs = q_all('SELECT * FROM avito_runs ORDER BY id DESC LIMIT 50');
  $log = q_all('SELECT * FROM avito_log ORDER BY id DESC LIMIT 100');
  $up = setting_raw('avito_uploads');
  $stLabel = ['processing' => ['На обработке', 'warn'], 'success' => ['Файл обработан', 'ok'], 'success_warning' => ['Есть ошибки в объявлениях', 'warn'], 'error' => ['Ошибка', 'err']];
  $wait = avito_upload_wait();
  a_head('Авито · История', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Загрузки, их результат и журнал</p></div>
    <div class="a-head-btns"><form method="post" action="/admin/avito/history"><?= csrf_field() ?><input type="hidden" name="act" value="uploads"><button class="a-btn a-btn-tone a-tone-sky" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('clock') ?><span>Обновить с Авито</span></button></form></div></div>
  <?= av_tabs('/history') ?>
  <?php if ($wait): ?><p class="a-muted av-wait">Следующую загрузку вручную можно запустить через <?= ceil($wait / 60) ?> мин — Авито разрешает не чаще раза в час.</p><?php endif; ?>
  <section class="a-card">
    <h2>Загрузки на стороне Авито</h2>
    <?php if (!$up || !$up['list']): ?><p class="a-muted"><?= $up ? 'Авито пока не обрабатывал файл сайта.' : 'Данных ещё нет — нажмите «Обновить с Авито» после первой загрузки.' ?></p>
    <?php else: ?><p class="a-muted">Обновлено <?= h(av_when($up['at'])) ?></p>
    <ul class="av-uploads">
      <?php foreach ($up['list'] as $u):
        [$lbl, $pill] = $stLabel[$u['status']] ?? [$u['status'] ?: '—', 'gray'];
        $stopped=0;
        foreach ($u['sections'] as $group) foreach ($group['sub']??[] as $part)
          if (in_array($part['slug']??'',['stopped_by_avito','removed_complete','removed_from_file'],true)
              || (empty($part['slug']) && ($part['title']??'')==='Снято с публикации')) $stopped+=(int)$part['count'];
        if ($stopped && $u['status']==='success') { $lbl='Обработано со снятиями'; $pill='warn'; } ?>
      <li><div><b><?= h($u['at'] ? ru_date(date('Y-m-d H:i:s', strtotime($u['at']))) : '—') ?></b><span class="a-pill a-pill-<?= h($pill) ?>"><?= h($lbl) ?></span>
        <small><?= h(['Url' => 'по расписанию', 'OpenAPI' => 'запуск из панели', 'Web' => 'вручную в кабинете', 'Email' => 'по почте'][$u['source']] ?? $u['source']) ?> · объявлений: <?= (int)$u['count'] ?></small></div>
        <?php if ($u['sections']): ?><p class="av-secs"><?php foreach ($u['sections'] as $sec): ?><span><?= h($sec['title']) ?>: <b><?= (int)$sec['count'] ?></b><?php if ($sec['sub']): ?> (<?= h(implode(', ', array_map(fn($x) => $x['title'] . ' — ' . $x['count'], $sec['sub']))) ?>)<?php endif; ?></span><?php endforeach; ?></p><?php endif; ?>
        <?php if ($stopped && $u===$up['list'][0]): ?>
          <p>В отчёте указаны снятые объявления. Перед следующей отправкой сайт проверит, какие из них уже вернулись в продажу. <a href="/admin/avito?st=off">Посмотреть снятые</a></p>
        <?php endif; ?>
        <?php foreach ($u['events'] as $e): ?><p class="av-why is-err"><?= h($e['text']) ?></p><?php endforeach; ?>
      </li>
      <?php endforeach; ?>
    </ul><?php endif; ?>
  </section>
  <section class="a-card"><h2>Запуски из панели</h2>
    <?php if (!$runs): ?><p class="a-muted">Запусков ещё не было.</p><?php else: ?>
    <ul class="av-log"><?php foreach ($runs as $r): ?><li class="<?= $r['error'] ? 'is-err' : '' ?>"><time><?= h(av_when($r['at'])) ?></time><span><b><?= h(['test' => 'Пробная загрузка (до обновления)', 'manual' => 'Загрузка вручную', 'auto' => 'Автоматически'][$r['kind']] ?? $r['kind']) ?></b> · объявлений в файле: <?= (int)$r['ads'] ?> · <?= h($r['result']) ?><?php if ($r['error']): ?><br><?= h($r['error']) ?><?php endif; ?></span></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </section>
  <section class="a-card"><h2>Журнал</h2>
    <?php if (!$log): ?><p class="a-muted">Пусто.</p><?php else: ?>
    <ul class="av-log"><?php foreach ($log as $l): ?><li class="<?= $l['level'] === 'error' ? 'is-err' : '' ?>"><time><?= h(av_when($l['at'])) ?></time><span><?= h($l['text']) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
  </section>
  <?php
  a_foot();
  return;
}

if ($sub !== '') { http_response_code(404); a_head('Не найдено', '/avito'); echo '<div class="a-card"><h1>Раздел не найден</h1><p><a href="/admin/avito">К объявлениям Авито</a></p></div>'; a_foot(); return; }

/** Только чтение. Порядок и отбор совпадают с первой страницей без фильтров.
 * Цены, готовность и выбор появятся после проверки каталога и повторов. */
function av_initial_list(): void {
  $rows=q_all('SELECT p.id, p.sku, p.name, a.title, c.name AS category, ph.file, ph.ext
    FROM products p LEFT JOIN categories c ON c.id=p.category_id
    LEFT JOIN avito_items a ON a.product_id=p.id
    LEFT JOIN photos ph ON ph.id=(SELECT pp.photo_id FROM product_photos pp
      WHERE pp.product_id=p.id ORDER BY pp.sort,pp.photo_id LIMIT 1)
    WHERE (p.published=1 AND coalesce(c.published,1)<>0) OR CAST(a.avito_id AS INTEGER)<>0
    ORDER BY p.sort,p.id LIMIT 24');
  if (!$rows) return;
  ?>
  <section class="a-card" data-avito-initial-list>
    <h2>Товары каталога</h2>
    <p class="a-muted">Проверяем цены и готовность объявлений. Карточки уже можно открыть.</p>
    <ul>
      <?php foreach ($rows as $row): ?>
      <li><a href="/admin/avito/preview/<?= (int)$row['id'] ?>">
        <?php if ($row['file'] && ($src=img_url($row,400))): ?><img src="<?= h($src) ?>" alt="" width="56" height="56" loading="lazy"><?php else: ?><?= a_icon('photo') ?><?php endif; ?>
        <span><strong><?= h(trim((string)$row['title']) ?: $row['name']) ?></strong><small><?= h($row['sku']) ?> · <?= h($row['category'] ?? 'Без категории') ?></small></span>
      </a></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php
  av_progress_flush();
}

/* ================= объявления ================= */
$filterOnly = ($_SERVER['HTTP_X_AVITO_FILTER'] ?? '') === '1';
if ($filterOnly) {
  private_headers();
  header('Content-Type: text/html; charset=utf-8');
} else {
  a_head('Авито', '/avito');
}
$listCsrf=csrf_field();
$restoreKey='av_restore_'.shop_id('avito');
$restoreSelection=$_SESSION[$restoreKey] ?? '';
if (!$filterOnly) unset($_SESSION[$restoreKey]);
$historyOptions = [
  '' => ['Все товары', ''],
  'new' => ['Новые для Авито', 'По этим товарам в выбранном кабинете нет истории выгрузки. Для отправки выберите статус «Готовы к отправке».'],
  'prior' => ['Уже выгружались', 'Эти товары попадали в XML или получили статус на Авито. Чтобы оставить только активные, выберите статус «Опубликовано».'],
  'in_file' => ['Есть в файле', 'Эти товары входят в последний сохранённый XML. Статус публикации указан у каждого товара.'],
  'limited' => ['Лимит правок', 'Объявления активны, но Авито отклонил правки по суточному лимиту. Обновите статусы и отметьте всю группу после указанного срока.'],
  'active_out' => ['Активны вне XML', 'При последней проверке объявления были активны на Авито, но в сохранённом XML их нет.'],
];
$history = $_GET['history'] ?? '';
if (!is_string($history) || !isset($historyOptions[$history])) {
  $history = 'invalid';
  $historyOptions[$history] = ['Фильтр недоступен', 'Выберите другой вариант выгрузки или сбросьте фильтры.'];
}
$f = [
  'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
  'st' => (string)($_GET['st'] ?? ''),
  'cat' => (int)($_GET['cat'] ?? 0),
  'brand' => av_brand_filter($_GET['brand'] ?? 0),
  'multiple' => is_owner() ? avito_multiple_filter($_GET['multiple']??'') : (isset($_GET['multiple'])?'invalid':''),
  'history' => $history,
  'sort' => (string)($_GET['sort'] ?? ''),
];
$requestedPage = max(1, (int)($_GET['page'] ?? 1));
$used = static fn($value) => !in_array($value, ['', null, 0], true);
$query = array_filter($f, $used);
$href = fn(array $o = []) => '/admin/avito' . (($qq = http_build_query(array_filter($o + $query, $used))) ? '?' . $qq : '');
if (!$filterOnly) {
  header('X-Accel-Buffering: no');
  ?>
<div class="a-page-head av-heading">
  <div class="a-list-name"><h1>Авито</h1><?= a_section_help('/avito', true) ?></div>
  <div class="a-head-btns">
    <a class="a-btn a-btn-ghost av-jump" href="#av-find" aria-label="К товарам"><?= a_icon('list') ?><span>К товарам</span></a>
    <?php if (avito_configured()): ?>
      <form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="sync"><input type="hidden" name="back" value="<?= h($href(['page'=>($requestedPage>1 ? $requestedPage : null)])) ?>"><button class="a-btn a-btn-soft" type="submit" id="av-refresh" aria-label="Обновить статусы">Обновить<span class="av-sync-label"> статусы</span></button></form>
    <?php elseif (is_owner()): ?>
      <a class="a-btn a-btn-soft" href="/admin/avito/settings#av-keys">Подключить API</a>
    <?php endif; ?>
  </div>
</div>
<?= av_tabs('') ?>
<?php
}
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
if (!$filterOnly) {
  av_progress_flush();
}
[$has, $counts, $total, $pages, $page, $pageRows, $index, $brandCounts] = admin_avito_page($f, $requestedPage, $filterOnly ? null : 'av_initial_list');
$cats = categories_all(false);
$selfHref = $href(['page' => $page > 1 ? $page : null]);
$feedMeta = setting_raw('avito_feed');
$readyHref=$href(['st'=>'ready','page'=>null]).'#av-find';
if (!$filterOnly):
  $sync = setting_raw('avito_sync');
  $wait = avito_upload_wait();
  $check = avito_check_snapshot();
  $profile = setting_raw('avito_profile');
  $source = setting_raw('avito_source_check');
  $read = setting_raw('avito_feed_read');
  $send = setting_raw('avito_send_result');
  $feedError = setting_raw('avito_feed_error');
  $automatic = $s['mode'] === 'all' && $s['enabled'];
  $verified = ($source['state'] ?? '') === 'verified';
  $confirmed = $verified && !empty($source['enabled']);
  $manual=$s['mode']!=='all';
  $hasPlan=!empty($has['planned']);
  $catalogIssue='';
  if (!$avitoHold) {
    try { avito_require_complete_import(true); }
    catch (AvitoBuildBusy $e) { $catalogIssue=$e->getMessage(); }
  }
  $needsSync=$catalogIssue!=='' && avito_status_review_needed();
  $canRequest=$manual && !$wait && $profile && $verified && avito_configured();
  $schedule='Расписание сайта '.($s['enabled']?'включено':'выключено').'. '.
    ($verified?'В Авито расписание '.($confirmed?'включено':'выключено').' по данным на '.av_when($source['at']??null).'.':'Расписание в Авито пока не подтверждено.');
  if ($verified && !empty($source['upload_mode']) && !$confirmed) $schedule=$source['message'];
  $next = match (true) {
    !empty($feedError) => ['Проверить каталог', '/admin/avito/audit'],
    !empty($has['rejected']) => ['Разобрать отклонённые', '/admin/avito?st=rejected'],
    !empty($has['hidden']) => ['Проверить скрытые', '/admin/avito?st=hidden'],
    empty($has['published']) && is_owner() => ['Загрузить товары', '/admin/products/mp#card-content'],
    !empty($has['schema']) => ['Загрузить поля категорий', '/admin/avito/categories'],
    !empty($has['problem']) => ['Проверить данные товаров', '/admin/avito/audit?filter=blocked'],
    empty($has['ready']) && is_owner() => ['Проверить источники', '/admin/avito/settings#av-sources'],
    !$avitoHold && !$profile && is_owner() => ['Подключить файл XML', '/admin/avito/settings#av-profile'],
    default => null,
  };
?>
<script>document.querySelector('[data-avito-initial-list]')?.remove()</script>
<section class="a-card av-overview">
  <div class="av-publish-main">
  <div class="av-publishing">
    <?php $individualOnly=!empty(setting_raw('avito_online')['hold']); if ($avitoHold): ?>
      <div role="status" data-avito-hold-notice>
        <h2><?= a_icon('alert') ?>Выгрузка приостановлена</h2>
        <p>Сайт не отправляет XML. Опубликованные объявления остаются на Авито.</p>
      </div>
    <?php elseif ($individualOnly): ?>
      <h2>Только выбранные товары</h2>
      <p><?php if (is_owner() && $manual && !$s['enabled'] && avito_configured()): ?>Шаг 1 из 3 · <?php endif; ?>Отметьте товары и нажмите «Выгрузить на Авито». Сначала вы увидите список готовых товаров. <?= setting_raw('avito_new_verified')?'Включена автопубликация новых товаров WB.':'По расписанию общий файл не передаётся.' ?></p>
      <?php if (is_owner() && ($waiting=avito_selection_pending())): ?>
        <form method="post" action="/admin/avito/act">
          <?= $listCsrf ?><input type="hidden" name="act" value="publish"><input type="hidden" name="back" value="/admin/avito">
          <input type="hidden" name="selection" value="<?= h(implode(',',array_column($waiting,'product_id'))) ?>">
          <p>Сохранены в XML, но без подтверждения Авито · <?= count($waiting) ?>. <?= h(implode(', ',array_slice(array_column($waiting,'sku'),0,3))) ?><?= count($waiting)>3?'…':'' ?></p>
          <button class="a-btn a-btn-soft">Проверить сохранённые · <?= count($waiting) ?></button>
        </form>
      <?php endif; ?>
    <?php else: ?>
      <h2><?= $manual ? ($canRequest?'Ручная отправка доступна':'Ручная выгрузка') : 'Выгрузка всего каталога' ?></h2>
      <?php if ($manual): ?>
        <p>Отметьте товары и нажмите «Выгрузить на Авито». Сначала откроется список готовых товаров.</p>
        <?php if ($wait): ?><p>Повторный запуск через <?= (int)ceil($wait/60) ?> мин. Проверять товары можно сейчас.</p><?php endif; ?>
        <?php if (!$hasPlan && !empty($feedMeta['count'])): ?><p data-avito-empty-plan>В новом XML — 0, в прошлом — <?= (int)$feedMeta['count'] ?>.</p><?php endif; ?>
      <?php else: ?>
        <p>В файл входят все подходящие товары. Правки попадут в XML с прежними ID.</p>
      <?php endif; ?>
      <?php if (!$manual || $s['enabled'] || $confirmed): ?><p><?= h($schedule) ?></p><?php endif; ?>
    <?php endif; ?>
    <?php if (avito_configured()): ?>
      <p data-avito-last-sync><?php if (!$sync): ?>Статусы Авито ещё не проверены.<?php elseif (!empty($sync['error']) || !empty($sync['live_error'])): ?>Сверка <?= h(av_when($sync['at']??null)) ?> не завершена. Данные могли устареть.<?php else: ?>Статусы обновлены <?= h(av_when($sync['at']??null)) ?><?= !empty($sync['unchecked'])?' · без подтверждения — '.(int)$sync['unchecked']:'' ?>.<?php endif; ?></p>
    <?php endif; ?>
    <?php if ($hasPlan && !empty($feedMeta['retained'])): ?><p><a href="/admin/avito/audit?filter=previous_feed">Проверить пропуски в прошлом XML (<?= (int)$feedMeta['retained'] ?>)</a></p><?php endif; ?>
    <?php if ($feedError): ?><p class="a-flash a-flash-err" role="alert"><?= h($feedError['message']) ?></p><?php endif; ?>
    <?php if (!$avitoHold && $send && $send['state'] !== 'accepted' && ($send['state'] !== 'waiting' || $wait)):  ?><p class="a-flash a-flash-warn">Последняя отправка <?= h(av_when($send['at'])) ?> · <?= h($send['message']) ?></p><?php endif; ?>
    <?php if (!$avitoHold && $source && !$verified): ?><p><?= h($source['message']) ?></p><?php endif; ?>
  </div>
  <div class="av-btns">
    <?php if (!$avitoHold && !$hasPlan && $manual): ?>
      <a class="a-btn a-btn-primary" href="<?= h($readyHref) ?>" data-av-ready-link>Выбрать готовые</a>
    <?php elseif (!$avitoHold && !$individualOnly): ?>
      <form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="rebuild"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
        <button class="a-btn a-btn-ghost" data-review-xml aria-label="Обновить общий XML"><span>Обновить<span class="av-xml-kind"> общий</span> XML</span></button>
      </form>
      <?php if ($feedMeta && q_val("SELECT 1 FROM avito_items WHERE excluded=0 AND (in_feed=1 OR test=1 OR avito_status='active') AND COALESCE(avito_status,'') NOT IN ('removed','blocked','unknown') LIMIT 1")): ?><a class="a-btn a-btn-soft" download href="/admin/avito/feed?download=1" aria-label="Скачать общий XML"><span>Скачать<span class="av-xml-kind"> общий</span> XML</span></a><?php endif; ?>
    <?php endif; ?>
  </div>
  </div>
    <?php if (is_owner()): ?>
    <details class="av-review-list av-import-text" id="av-inbound" data-avito-bridge data-auto="0" data-shop-id="<?= shop_id('avito') ?>" data-bridge-owner="<?= h(av_bridge_owner()) ?>">
      <summary>Описания с Авито</summary>
      <div class="av-import-body">
        <p>Сайт сам составляет описание для Авито из данных товара. Посмотреть результат можно в предпросмотре. Сохранённый вручную текст имеет приоритет. На витрине остаётся описание Wildberries.</p>
        <p class="a-muted">Если вы уже исправили описание в кабинете Авито, его можно перенести через таблицу или расширение. После переноса проверьте текст перед повторной отправкой.</p>
        <label class="av-chk"><input type="checkbox" data-bridge-auto autocomplete="off">Принимать тексты через открытую вкладку (дополнительный режим)</label>
        <p role="status" data-bridge-status>Фоновое подключение расширения работает независимо от этой отметки. Публикация при приёме не запускается.</p>
        <form action="/admin/avito/act" enctype="multipart/form-data" method="post" data-import-form>
          <?= $listCsrf ?><input type="hidden" name="back" value="<?= h($selfHref) ?>#av-inbound"><input type="hidden" name="act" value="owner_export">
          <label>Или загрузите актуальные объявления из кабинета в XLSX с колонками AvitoId и Description<input type="file" name="listings" accept=".xlsx" required></label>
          <button class="a-btn a-btn-soft" data-confirm="Принять тексты активных объявлений по их номерам? Собственные правки и спорные тексты останутся на проверке.">Принять описания из Excel</button>
        </form>
        <p class="a-muted">История загрузок содержит прежние версии. Для переноса правок нужна таблица с текущими описаниями. Последние пять версий доступны в карточке.</p>
        <?php $poll=setting_raw('avito_text_poll'); if ($poll && $poll['account']===avito_selection_account()): ?>
          <p class="a-muted">Сверка онлайн-таблицы · <?= h(av_when($poll['at'])) ?>. Принято <?= (int)$poll['accepted'] ?>, на проверке <?= (int)$poll['pending'] ?>, пропущено <?= (int)$poll['skipped'] ?>.</p>
        <?php endif; ?>
        <?php $recent=(array)setting_raw('avito_inbound_recent'); if ($recent): ?>
          <h3>Последние поступления</h3>
          <ul><?php foreach (array_slice($recent,0,20,true) as $pid=>$entry): ?><li><a href="/admin/avito/preview/<?= (int)$pid ?>#av-description"><?= h($entry['sku']) ?></a><span><?= $entry['pending']?'Нужна проверка':'Принято' ?> · <?= h(av_when($entry['at'])) ?></span></li><?php endforeach; ?></ul>
        <?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
  <?php if (!$avitoHold && !empty($feedMeta['count'])): ?>
    <?php if (avito_configured() && is_owner()): $online=(array)setting_raw('avito_online'); ?>
      <?php $newOption=setting_raw('avito_new_verified'); $newStatus=setting_raw('avito_new_last'); ?>
      <?php if ($newOption || ($individualOnly && $manual && !$s['enabled'])): ?>
        <details class="av-review-list av-import-text" id="av-only-new">
          <summary>Автопубликация новых товаров WB · <?= $newOption?'включена':'выключена' ?></summary>
          <div class="av-import-body">
            <p>Только новые карточки, впервые импортированные из подключённых магазинов WB после включения. До 25 за запуск. Смена артикула у существующей карточки не создаёт новое объявление.</p>
            <p>Описания новых товаров сайт составит автоматически. В общий файл попадут актуальные цены и заголовки прежних объявлений из Авито. Если они изменятся во время сборки, сайт отложит отправку до следующей проверки.</p>
            <?php if ($newOption && $newStatus): ?><p><?= h(av_when($newStatus['at'])) ?> · <?= h($newStatus['message']) ?></p><?php endif; ?>
            <form action="/admin/avito/act" method="post">
              <?= $listCsrf ?><input type="hidden" name="act" value="new_verified"><input type="hidden" name="back" value="<?= h($selfHref) ?>#av-only-new">
              <?php if ($newOption): ?><button class="a-btn a-btn-ghost" name="stop_new" value="1">Выключить автопубликацию новых</button>
              <?php else: ?>
                <label class="av-chk"><input type="checkbox" name="allow_new" value="new_wb" required>Разрешаю передавать сверенный общий файл для новых товаров каждый час. Возможны списания за размещение.</label>
                <button class="a-btn a-btn-soft" data-confirm="Запускать загрузку будущих товаров автоматически? Проверьте тариф и лимиты оплаты в Авито.">Включить только новые товары WB</button>
              <?php endif; ?>
            </form>
          </div>
        </details>
      <?php endif; ?>
    <details class="av-review-list" id="av-online">
      <summary>Правки на Авито<?= !empty($online['hold'])?' · файл защищён':'' ?></summary>
      <?php if (avito_selection_window()): ?><p role="status">Авито может получить только проверенную версию до <?= h(date('H:i',setting_raw('avito_selection_window')['until'])) ?>.</p><?php endif; ?>
      <?php if (!empty($online['at'])): ?><p>Таблица сверена <?= h(av_when($online['at'])) ?>. Изменено записей — <?= (int)$online['count'] ?>.</p><?php endif; ?>
      <p>После исправления кодов в онлайн-таблице нажмите «Сверить с Авито». Сайт сравнит данные по ID. До подтверждения новой таблицы сайт не отдаст старый XML.</p>
      <p>Перед правкой прямо в объявлении включите защиту. Она остановит выдачу файла для всего кабинета. Скопируйте изменения в карточку сайта перед снятием защиты. Авито не передаёт все эти правки через API.</p>
      <form method="post" class="av-btns" action="/admin/avito/act">
        <?= $listCsrf ?><input type="hidden" name="back" value="<?= h($selfHref) ?>">
        <button class="a-btn a-btn-soft" name="act" value="online_review" formnovalidate>Сверить с Авито</button>
        <?php if (empty($online['hold'])): ?><input type="hidden" name="hold" value="1">
        <button class="a-btn a-btn-ghost" name="act" value="online_hold">Защитить от перезаписи</button>
        <?php else: ?><label class="av-chk"><input type="checkbox" name="checked" required value="full_profile">Я сверил правки и разрешаю передачу всего файла. Авито может заменить ручные изменения.</label>
        <button class="a-btn a-btn-ghost" name="act" value="online_hold">Разрешить общий файл</button><?php endif; ?>
      </form>
    </details>
    <?php endif; ?>
    <details class="av-review-list" data-price-tools>
      <summary>Обновить цены из WB</summary>
      <p>Только активные объявления текущего XML. Чтобы выбрать часть товаров, отметьте их в списке и откройте «Действия».</p>
      <form method="post" class="av-btns" action="/admin/avito/act">
        <?= $listCsrf ?><input type="hidden" name="act" value="wb_prices"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
        <label class="av-inline-field">Изменение от цены WB, %<input type="number" name="wb_percent" min="-90" max="100" step="0.01" value="0"></label>
        <button class="a-btn a-btn-soft" type="submit">Проверить все цены</button>
        <?php if ($priceUndo=setting_raw('avito_price_undo')): ?><button class="a-btn a-btn-ghost" type="submit" name="price_action" value="undo" formnovalidate>Вернуть цены до <?= h(av_when($priceUndo['at'])) ?></button><?php endif; ?>
      </form>
      <p class="a-muted">0 — вернуть цену WB, отбросив копейки как в обычной выгрузке. Для скидки 5% укажите −5, для наценки 5% укажите 5. Поправка фиксирует сумму в рублях. Можно отменить последнюю операцию. Сначала откроется проверка.</p>
    </details>
  <?php endif; ?>
  <div class="av-overview-foot">
  <div class="av-secondary">
    <?php if ($next): ?><a href="<?= h($next[1]) ?>"><?= h($next[0]) ?></a><?php endif; ?>
    <?php if (is_owner()): ?><a href="/admin/avito/settings#av-upload">Настройки выгрузки</a><?php endif; ?>
  </div>
  <details class="av-diagnostics">
    <summary>Расписание и история XML <?= a_icon('chevron') ?></summary>
    <?php if ($manual && !empty($s['new_wb_after'])): ?><p>Новые товары WB добавляются автоматически с <?= h(date('d.m.Y H:i',$s['new_wb_after'])) ?>. <a href="/admin/avito/settings#av-upload">Изменить</a></p><?php endif; ?>
    <?php if (avito_configured()): ?><p>После изменений в кабинете Авито нажмите «Обновить статусы».</p><?php endif; ?>
    <?php if (is_owner() && ($s['no_wb']??'')==='skip'): ?><p>Без своей цены или цены WB товар пропускается. <a href="/admin/avito/settings#av-price">Выбрать источник цены</a></p><?php endif; ?>
    <?php if (!$hasPlan && !empty($feedMeta['retained'])): ?>
      <p><a href="/admin/avito/audit?filter=previous_feed">Проверить пропуски в прошлом XML (<?= (int)$feedMeta['retained'] ?>)</a></p>
    <?php endif; ?>
    <?php if (!$avitoHold && $manual && !$s['enabled'] && !$confirmed): ?><p><?= h($schedule) ?> Для ручной отправки расписание сайта не требуется.</p><?php endif; ?>
    <?php if ($catalogIssue!==''): ?>
      <p data-avito-all-issue><b>Выгрузка всего каталога</b> · <?= h($catalogIssue) ?><?php if (!$needsSync && admin_can('marketplaces')): ?> <a href="/admin/products/mp#card-content">Проверить импорт</a><?php endif; ?></p>
    <?php endif; ?>
    <?php if (!$individualOnly && !$avitoHold && !$catalogIssue && is_owner() && (!$automatic || !$confirmed)): ?>
      <form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="auto_enable"><label class="av-chk"><input type="checkbox" name="all_confirm" value="all" required>Включить весь каталог, включая новые товары. Возможны списания за размещение.</label>
        <button class="a-btn a-btn-soft" data-confirm="Включить автопубликацию всех готовых товаров выбранных магазинов, включая будущие? Возможны расходы."><?= $automatic ? 'Подтвердить расписание Авито' : 'Включить автопубликацию' ?></button>
      </form>
    <?php endif; ?>
    <?php if ($avitoHold): ?>
      <p>Расписание сайта <?= $s['enabled'] ? 'включено' : 'выключено' ?>. Выгрузка по расписанию на паузе. <?= $confirmed ? 'Авито подтвердил расписание ' . h(av_when($source['at'] ?? null)) . '.' : 'Расписание в Авито не подтверждено.' ?></p>
    <?php endif; ?>
    <?php if ($send && ($avitoHold || $send['state'] === 'accepted')): ?><p>Последняя отправка <?= h(av_when($send['at'])) ?> · <?= h($send['message']) ?></p><?php endif; ?>
    <p><?= !$profile ? 'Источник не подтверждён.' : (avito_profile_manual() ? 'Ссылка отмечена как подключённая.' : 'Источник настроен через API.') ?> <?php if (is_owner()): ?><a href="/admin/avito/settings#av-profile">Настройки подключения</a><?php endif; ?></p>
    <?php if ($source && ($verified || $avitoHold)): ?><p><?= h($source['message']) ?></p><?php endif; ?>
    <p>Последний файл <?= $feedMeta ? 'содержит ' . av_n((int)$feedMeta['count'], 'товар', 'товара', 'товаров') . ' · ' . h(av_when($feedMeta['at'])) : 'ещё не создан' ?>.</p>
    <p>Последнее чтение ссылки <?= $read ? h(av_when($read['at'])) . (!empty($read['stale']) ? ' (старый файл)' : '') : 'не зафиксировано' ?>. Публикацию подтверждает статус «Опубликовано».</p>
    <?php if (!$individualOnly && !$avitoHold && ($hasPlan || !$manual)): ?><p>«Обновить общий XML» покажет изменения перед сохранением и отправкой. «Скачать общий XML» создаст копию для проверки без изменения файла по ссылке.</p><?php endif; ?>
  </details>
  </div>
</section>
<?php if (!empty($sync['live_error'])): ?><div class="a-flash a-flash-warn">Статусы могут быть устаревшими. Нажмите <a href="#av-refresh">«Обновить статусы»</a>. Если это не поможет, обратитесь к техническому специалисту.</div><?php endif; ?>
<?php if ($check && empty($check['token']) && $check['error']): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($check['error']) ?> <?php if (is_owner()): ?><a href="/admin/avito/settings#av-keys">Проверить снова</a><?php endif; ?></span></div><?php endif; ?>
<?php endif; ?>

<div class="a-card av-tools" id="av-find">
<button hidden type="button" class="av-compact-toggle" aria-expanded="false" aria-controls="av-quick av-options">Статусы и фильтры<b></b><?= a_icon('chevron') ?></button>
<nav class="av-statuses" id="av-quick" aria-label="Быстрые фильтры" data-avito-statuses>
  <?php foreach ([
    ['ready', 'Готовы', $counts['ready']],
    ['feed', 'В новом XML', $counts['feed']],
    ['active', 'Опубликовано', $counts['active']],
    ['review', 'В обработке', $counts['review'] + $counts['wait']],
    ['rejected', 'Отклонено', $counts['rejected']],
    ['off', 'Снято', $counts['off']],
    ['problem', 'Нужны данные', $counts['problem']],
    ['schema', 'Нет схемы', $counts['schema']],
  ] as [$k, $label, $n]): ?>
  <a data-avito-status="<?= h($k) ?>"
     href="<?= h($href(['st' => $f['st'] === $k ? null : $k, 'page' => null])) ?>"<?= $f['st'] === $k ? ' aria-current="true"' : '' ?>>
    <span><?= h($label) ?></span> <b<?= !$n ? ' class="av-zero"' : '' ?>><?= $n ?></b>
  </a>
  <?php endforeach; ?>
</nav>

<form class="a-filters av-filters<?= is_owner()?' av-multiple-filters':'' ?>" method="get" action="/admin/avito" data-avito-filters>
  <label><span class="av-search-title">Поиск по товарам</span><span class="av-search-query">Артикул, OEM, название</span><span class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Артикул, OEM, название" aria-label="Артикул, OEM или название"></span></label>
  <div id="av-options">
  <label class="av-history">Выгрузка<select name="history" aria-label="Выгрузка">
    <?php foreach ($historyOptions as $k => [$label]): ?><option value="<?= h($k) ?>"<?= $history === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
  </select></label>
  <label>Статус<select name="st" aria-label="Статус"><?php foreach (['' => 'Все статусы', 'ready' => 'Готовы к отправке', 'feed' => 'В следующий XML', 'former'=>'В прошлом XML ('.$counts['former'].')', 'unknown'=>'Нет подтверждения ('.$counts['unknown'].')', 'active' => 'Опубликовано', 'review' => 'На проверке', 'rejected' => 'Отклонено', 'hidden' => 'Скрыто ('.$counts['hidden'].')', 'off' => 'Все снятые', 'archived'=>'В архиве ('.$counts['archived'].')', 'removed'=>'Удалено ('.$counts['removed'].')', 'problem' => 'Нужны данные', 'fitment'=>'Нет совместимости ('.$counts['fitment'].')', 'codeconflict'=>'Коды расходятся ('.$counts['codeconflict'].')', 'schema' => 'Ожидают схему', 'out' => 'Не выгружаются', 'excluded' => 'Отмечены «Не выгружать»', 'nowb' => 'Без цены WB', 'own' => 'Своя скидка или цена'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['st'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
  <label>Категория<select name="cat" aria-label="Категория"><option value="">Все</option><?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $f['cat'] === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select></label>
  <?php
    $brandNames=[];
    foreach (av_alpha(brands_all(false)) as $b) $brandNames[(int)$b['id']]=$b['name'];
    $brandNames[-1]='Без бренда';
    $activeBrands=$f['brand'] ? array_map('intval',explode(',',(string)$f['brand'])) : [];
    foreach ($activeBrands as $id) $brandNames[$id]??='Бренд недоступен';
  ?>
  <div class="av-brand-pick">
    <label for="av-brand-select">Бренды</label>
    <select name="brand" id="av-brand-select" aria-label="Бренды">
      <option value="">Все бренды</option>
      <?php if (count($activeBrands)>1): ?><option value="<?= h($f['brand']) ?>" selected data-combination><?= h(av_brand_label($f['brand'])) ?></option><?php endif; ?>
      <?php foreach ($brandNames as $id=>$name): ?>
        <option value="<?= (int)$id ?>" data-count="<?= (int)($brandCounts[$id]??0) ?>"<?= $f['brand']===$id?' selected':'' ?>><?= h($name) ?></option>
      <?php endforeach; ?>
    </select>
    <button id="av-brand-open" type="button" class="a-btn a-btn-ghost" aria-haspopup="dialog" aria-controls="av-brand-dialog" hidden>
      <span>Все бренды</span><?= a_icon('chevron') ?>
    </button>
  </div>
  <?php if (is_owner()): ?>
    <label>Несколько штук
      <select name="multiple" aria-label="Несколько штук в наличии">
        <?php foreach ([''=>'Все товары','on'=>'Включено','off'=>'Выключено','unlimited'=>'Без ограничения','counted'=>'С количеством','out'=>'Закончились','missing'=>'Нет данных','pending'=>'Ждут проверки','unconfirmed'=>'Не подтверждено'] as $value=>$label): ?>
          <option value="<?= h($value) ?>"<?= $f['multiple']===$value?' selected':'' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
        <?php if ($f['multiple']==='invalid'): ?><option value="invalid" selected>Сбросьте фильтр</option><?php endif; ?>
      </select>
    </label>
  <?php endif; ?>
  <label>Порядок<select name="sort" aria-label="Порядок"><?php foreach (['' => 'По каталогу', 'name' => 'По названию', 'price_desc' => 'Сначала дорогие', 'price_asc' => 'Сначала дешёвые', 'updated' => 'Недавно обновлённые'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
  </div>
  <button class="a-btn a-btn-soft" type="submit">Найти</button>
  <a class="a-btn a-btn-ghost" href="/admin/avito" data-avito-filter-link>Сбросить</a>
</form>
<dialog id="av-brand-dialog" class="av-dialog" aria-labelledby="av-brand-title">
  <div class="av-dialog-head">
    <h2 id="av-brand-title">Фильтр по брендам</h2>
    <button class="a-btn a-btn-ghost" type="button" data-clear>Сбросить</button>
  </div>
  <input type="search" aria-label="Найти бренд" placeholder="Найти бренд" autocomplete="off">
  <label class="av-brand-all">
    <input type="checkbox" data-brands-all>
    <span>Все бренды</span><small>Товаров</small>
  </label>
  <div class="av-brand-choices"></div>
  <p data-empty hidden>По этому запросу нет брендов</p>
  <div class="av-brand-totals" role="status"><span data-brand-totals></span><strong data-product-totals></strong></div>
  <div class="av-brand-apply">
    <button type="button" class="a-btn a-btn-ghost" data-cancel>Отмена</button>
    <button type="button" class="a-btn a-btn-primary" data-apply>Применить фильтр</button>
  </div>
</dialog>
<p class="av-filter-feedback a-muted" role="status" data-avito-filter-feedback></p>
<form id="av-bulk" class="av-bulk" method="post" action="/admin/avito/act" data-avito-bulk<?= $avitoHold ? ' data-avito-hold' : '' ?>>
  <?= $listCsrf ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
  <input type="hidden" name="scope" value="selected">
  <input type="hidden" name="selection" value="<?= h($restoreSelection) ?>">
  <input type="hidden" name="doc_snapshot" disabled>
  <script type="application/json" data-avito-index><?= json_encode($index, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  <div class="av-bulk-sel">
    <label class="av-chk"><input type="checkbox" data-avito-all> На странице <span data-page-size><?= count($pageRows) ?></span></label>
    <label class="av-chk"><input type="checkbox" data-select-filter> Все по фильтру <span data-avito-filter-count><?= $total ?></span></label>
    <button class="a-btn a-btn-ghost a-btn-sm" type="button" data-clear-selection>Снять выбор</button>
  </div>
  <div class="av-selection" aria-live="polite"><strong>Выбрано <output data-avito-count>0</output></strong><span data-avito-scope-hint>Отметьте товары для отправки или изменения.</span></div>
  <div class="av-bulk-actions">
    <button class="a-btn a-btn-soft" type="button" data-avito-bulk-open hidden>Действия</button>
    <button class="a-btn a-btn-primary" type="submit" name="publish_selected" value="1" formnovalidate<?= $avitoHold ? ' disabled' : '' ?>>Выгрузить на Авито</button>
  </div>
  <dialog class="av-dialog" data-avito-bulk-dialog aria-labelledby="av-bulk-title">
    <header class="av-dialog-head">
      <h2 id="av-bulk-title">Действия · выбрано <span data-dialog-count></span></h2>
      <button type="button" class="a-btn a-btn-soft a-btn-sm" data-avito-bulk-close autofocus>Закрыть</button>
    </header>
    <div class="av-bulk-options">
    <?php if (is_owner() && !$avitoHold): ?>
    <section class="av-bulk-panel av-stock-group" data-stock-group hidden>
      <div class="av-stock-heading">
        <h3>Остатки на Авито</h3>
        <button type="button" class="av-stock-link" data-stock-last>Последняя операция</button>
      </div>
      <div data-stock-entry>
        <div class="av-stock-line">
          <label for="av-group-qty">Штук в каждом объявлении</label>
          <input type="text" inputmode="numeric" id="av-group-qty" placeholder="Например, 20" autocomplete="off" aria-describedby="av-qty-note">
          <button type="button" class="a-btn a-btn-primary" data-stock-plan>Установить остаток</button>
        </div>
        <p id="av-qty-note">Сначала покажем список. Указанное количество заменит прежний остаток в каждом объявлении.</p>
      </div>
      <div data-stock-review hidden>
        <strong data-stock-heading></strong>
        <progress value="0" max="1" hidden aria-label="Обработано объявлений"></progress>
        <p data-stock-info></p>
        <label class="av-chk" data-stock-order hidden><input type="checkbox"><span></span></label>
        <details data-stock-report hidden>
          <summary></summary>
          <ul></ul>
        </details>
        <label class="av-chk" data-stock-zero hidden><input type="checkbox"> Подтверждаю нулевой остаток. Купить эти товары с доставкой может стать невозможно.</label>
        <div class="av-btns">
          <button type="button" class="a-btn a-btn-primary" data-stock-send hidden></button>
          <button type="button" class="a-btn a-btn-soft" data-stock-back hidden>Назад</button>
          <button type="button" class="a-btn a-btn-soft" data-stock-stop hidden>Остановить</button>
          <button type="button" class="a-btn a-btn-primary" data-stock-refresh hidden>Обновить список</button>
        </div>
      </div>
      <p data-stock-message role="status" aria-live="polite"></p>
    </section>
    <?php endif; ?>
    <section class="av-bulk-panel"><h3>Цена и скидка</h3><div class="av-bulk-price"><div class="av-bulk-disc"><label for="av-bulk-discount" class="a-lbl">Скидка, %</label><div class="discount-step"><input id="av-bulk-discount" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div><button class="a-btn a-btn-tone a-tone-mint" type="submit" name="op" value="discount">Задать скидку</button></div>
    <?php if (!$avitoHold): ?><div class="av-bulk-price">
      <label class="av-inline-field">Изменение от WB, %<input type="number" name="wb_percent" min="-90" max="100" step="0.01" value="0"></label>
      <button class="a-btn a-btn-soft" type="submit" name="op" value="wb_price" formnovalidate>Проверить цены WB</button>
    </div><p>0 — вернуть цену WB. Можно указать скидку со знаком минус или наценку. Только активные товары в XML.</p><?php endif; ?>
    <div class="av-bulk-reset"><button class="a-btn a-btn-soft" type="submit" name="op" value="discount_reset" formnovalidate>Сбросить скидку</button><button class="a-btn a-btn-soft" type="submit" name="op" value="price_reset" formnovalidate>Сбросить свою цену и название</button></div></section>
    <section class="av-bulk-panel"><h3>Участие в выгрузке</h3><p><?php if (!empty(setting_raw('avito_online')['hold'])): ?>Исключение убирает товар из плана. Чтобы снять действующее объявление, снимите его в кабинете Авито и нажмите «Обновить статусы».<?php else: ?>Исключение действует при пересборке общего файла. После его обработки Авито может снять объявление.<?php endif; ?></p><button class="a-btn a-btn-tone a-tone-danger" type="submit" name="op" value="exclude" formnovalidate>Исключить из выгрузки</button><button class="a-btn a-btn-soft" type="submit" name="op" value="include" formnovalidate>Вернуть в выгрузку</button></section>
    <?php if (is_owner()): ?>
    <section class="av-bulk-panel av-flag-check">
      <h3>Несколько штук в наличии</h3>
      <p>Проверим отметку у выбранных активных объявлений. Остатки и цены останутся прежними.</p>
      <div class="av-btns">
        <button type="button" class="a-btn a-btn-soft" data-multiple-check>Проверить отметки на Авито</button>
        <button type="button" class="a-btn a-btn-ghost" data-multiple-stop hidden>Остановить</button>
        <button type="button" class="a-btn a-btn-ghost" data-multiple-refresh hidden>Обновить список</button>
      </div>
      <p role="status" data-multiple-message></p>
      <a href="/admin/avito/settings#av-stock">Остатки и отчёт по всем объявлениям</a>
    </section>
    <section class="av-bulk-panel av-bulk-docs"><h3>Разрешительные документы</h3>
      <p data-doc-summary></p>
      <details data-doc-review><summary>Проверить артикулы для подтверждения</summary><div data-doc-skus></div></details>
      <label class="av-chk"><input type="checkbox" name="document_attestation" value="1"> Подтверждаю, что для товаров из списка выше все обязательные документы указаны, а остальные не требуются. Несу ответственность за достоверность данных.</label>
      <button class="a-btn a-btn-soft" type="submit" name="op" value="document_confirm" formnovalidate>Сохранить подтверждение</button>
    </section>
    <?php else: ?><p class="av-bulk-docs a-muted">Подтверждение документов доступно владельцу сайта.</p>
    <?php endif; ?>
    </div>
  </dialog>
  <details class="av-catalog-send"><summary>Весь каталог <?= a_icon('chevron') ?></summary>
    <?php if (!empty($catalogIssue)): ?>
      <p><?= h($catalogIssue) ?><?php if ($manual): ?> Для ручной отправки выберите проверенные позиции в списке.<?php endif; ?></p>
      <?php if (!$needsSync && admin_can('marketplaces')): ?><a class="a-btn a-btn-soft" href="/admin/products/mp#card-content">Проверить импорт</a><?php endif; ?>
    <?php else: ?>
    <p>Фильтры и отметки не учитываются. В файл войдут все готовые товары, кроме исключённых.</p>
    <button class="a-btn a-btn-soft" name="publish_catalog" value="1" formnovalidate<?= $avitoHold ? ' disabled' : '' ?>>Проверить весь каталог перед отправкой</button>
    <?php endif; ?>
  </details>
</form>
</div>

<div data-avito-results data-ready-href="<?= h($readyHref) ?>" data-rounding="<?= (int)$s['rounding'] ?>">
<p class="a-muted av-count">
  <span data-av-result-total><?= av_n($total, 'товар', 'товара', 'товаров') ?><?= $pages > 1 ? ' · Страница ' . $page . ' из ' . $pages : '' ?></span>
  <span>Новый XML — <?= (int)$counts['feed'] ?><?php if ($feedMeta): ?> · <a data-avito-filter-link href="<?= h($href(['st'=>'former','page'=>null])) ?>">Прошлый XML — <?= (int)$counts['former'] ?></a> (<?= h(av_when($feedMeta['at'])) ?>)<?php endif; ?></span>
</p>
<?php if ($f['multiple']!==''): ?><p class="a-hint">По отметке отобраны только активные объявления. Чтобы сверить их с Авито, выберите товары и нажмите «Действия» → «Проверить отметки на Авито».</p><?php endif; ?>
<?php if ($history !== ''): ?><p class="a-hint" data-history-hint><?= h($historyOptions[$history][1]) ?></p><?php endif; ?>
<?php if (in_array($f['st'],['off','archived','removed'],true)): ?>
  <p class="a-hint" data-off-breakdown><a data-avito-filter-link href="<?= h($href(['st'=>'archived','page'=>null])) ?>">В архиве — <?= $counts['archived'] ?></a> · <a data-avito-filter-link href="<?= h($href(['st'=>'removed','page'=>null])) ?>">Удалено — <?= $counts['removed'] ?></a>. Для архива отметьте товары и выберите «Действия» → «Вернуть в выгрузку». Удалённые объявления не возвращаются автоматически.</p>
<?php endif; ?>
<?php if (!$pageRows): ?>
  <div class="a-card a-empty"><p><?= $query ? 'Ничего не нашли.' : 'Каталог пуст.' ?></p><?php if ($query): ?><a class="a-btn a-btn-soft" href="/admin/avito" data-avito-filter-link>Сбросить фильтры</a><?php elseif (is_owner()): ?><a class="a-btn a-btn-soft" href="/admin/products/mp#card-content">Загрузить товары</a><?php endif; ?></div>
<?php else: ?>

<ul class="av-list" data-avito-rows>
  <?php foreach ($pageRows as $row) echo av_row($row, $cats, $selfHref); ?>
</ul>
<?php endif; ?>
<?php if ($pages > 1): ?><nav class="av-pages" aria-label="Страницы"><?php if ($page > 1): ?><a data-avito-filter-link href="<?= h($href(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>" aria-label="Предыдущая страница">‹</a><?php endif; ?><?php for ($i = 1; $i <= $pages; $i++): if ($i > 1 && $i < $pages && abs($i - $page) > 2) { if ($i === 2 || $i === $pages - 1) echo '<span>…</span>'; continue; } ?><a data-avito-filter-link href="<?= h($href(['page' => $i > 1 ? $i : null])) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?><?php if ($page < $pages): ?><a data-avito-filter-link href="<?= h($href(['page' => $page + 1])) ?>" aria-label="Следующая страница">›</a><?php endif; ?></nav><?php endif; ?>
</div>
<?php if (!$filterOnly) { echo '<span hidden data-avito-loaded></span>'; a_foot(); }
