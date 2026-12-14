<?php
/** Раздел «Авито»: объявления (цены, скидки, пробная партия, исключения, статусы), категории, настройки, история. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__.'/list-cache.php';
$sub = $a[1] ?? '';
$s = avito_settings();
$back = function (string $fallback = '/admin/avito') {
  $to = (string)($_POST['back'] ?? '');
  return strpos($to, '/admin/avito') === 0 && !preg_match('~[\r\n]~', $to) ? $to : $fallback;
};
$ajax = ($_SERVER['HTTP_X_AVITO'] ?? '') === '1';

/* ---------- общие части ---------- */
function av_tabs(string $on): string {
  $tabs = ['' => 'Объявления', '/categories' => 'Категории', '/codes' => 'Коды товара', '/audit' => 'Проверка каталога', '/settings' => 'Настройки', '/history' => 'История загрузок'];
  $o = '<nav class="a-tabs av-tabs" aria-label="Разделы Авито">';
  foreach ($tabs as $p => $t) $o .= '<a href="/admin/avito' . $p . '"' . ($p === $on ? ' aria-current="page"' : '') . '>' . h($t) . '</a>';
  return shop_panel('avito').$o . '</nav>';
}
function av_when(?string $at): string { return $at ? ru_date($at) : '—'; }
function av_pct($v): string { return rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }
function av_rub($n): string { return number_format(round((float)$n), 0, ',', ' ') . ' ₽'; }
function av_n(int $n, string $one, string $few, string $many): string { return $n . ' ' . plural($n, $one, $few, $many); }
/** Список по алфавиту (ё = е, без учёта регистра), ключи сохраняются */
function av_alpha(array $rows, string $key = 'name'): array { return names_alpha($rows, $key); }
/** Шаги запуска: что сделано, что дальше */
function av_steps(array $s): array {
  $check = avito_check_snapshot();
  $keys = avito_configured();
  $prof = (bool)setting_raw('avito_profile');
  return [
    ['Ключи API (для статусов и запуска)', $keys && (!$check || $check['token']), '/admin/avito/settings#av-keys', 'Для XML через кабинет не обязательны'],
    ['Категории', setting_raw('avito_cats') !== null, '/admin/avito/categories', 'разделы Авито для категорий сайта'],
    ['Источник XML', $prof, '/admin/avito/settings#av-profile', 'Добавьте ссылку в кабинете Авито или через API'],
    ['Выбор товаров', (bool)q_val('SELECT COUNT(*) FROM avito_items WHERE in_feed=1 OR test=1'), '/admin/avito', 'Отметьте товары или выберите категорию и нажмите «Отправить на Авито»'],
  ];
}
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
    <a class="av-img" href="/admin/avito/preview/<?= $id ?>" title="Как увидит Авито"><?php if ($ph && ($src = img_url($ph, 400))): ?><img src="<?= h($src) ?>" alt="" loading="lazy" width="64" height="64"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
    <div class="av-main">
      <a class="av-name" href="/admin/avito/preview/<?= $id ?>" title="<?= h($p['name']) ?>"><?= h($title) ?></a>
      <p class="av-meta"><span class="av-sku"><?= h($p['sku']) ?></span><span><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></span><?php if (!empty($row['oem_info']['original'])): ?><span>OEM: <?= h($row['oem_info']['original']) ?></span><?php endif; ?></p>
      <p class="av-tags" data-avito-tags><?php if (($row['doc_state'] ?? '') === 'ok'): ?><span class="av-tag">Подтверждение сохранено</span><?php endif; ?><?php if (!empty($it['in_feed'])): ?><span class="av-tag">В последнем XML</span><?php endif; ?><?php if ((int)$it['excluded']): ?><span class="av-tag av-tag-off">Не выгружать</span><?php endif; ?><?php if ($it['discount'] !== null): ?><span class="av-tag av-tag-own">Своя скидка</span><?php endif; ?><?php if ($it['price_fixed']): ?><span class="av-tag av-tag-own">Своя цена</span><?php endif; ?></p>
    </div>
    <div class="av-st" data-avito-st>
      <p class="av-st-top"><span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span><?php if ($it['avito_url']): ?> <a href="<?= h($it['avito_url']) ?>" target="_blank" rel="noopener">На Авито <?= a_icon('external') ?></a><?php endif; ?></p>
      <?php if (!$row['problems'] && in_array($st['k'], ['rejected', 'hidden'], true)): ?>
        <small class="av-row-ready">Текущий XML готов</small>
      <?php endif; ?>
      <small class="av-row-price"><?= $pr['price'] !== null ? h(av_rub($pr['price'])) : 'Цена не рассчитана' ?></small>
      <?php $issues = array_values(array_unique(array_filter(array_merge([$st['why']], $row['problems'], $row['warnings'])))); ?>
      <?php if ($issues): ?><a class="av-text-action" href="/admin/avito/preview/<?= $id ?>#av-issues">Причины и замечания (<?= count($issues) ?>)</a><?php endif; ?>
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
          <div class="av-pc"><span>Цена WB</span><b data-avito-wb><?= $pr['wb'] !== null ? h(av_rub($pr['wb'])) : '—' ?></b></div>
          <div class="av-pc av-pc-disc"><label for="avd-<?= $id ?>">Скидка, %</label>
            <div class="discount-step"><input id="avd-<?= $id ?>" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $it['discount'] !== null ? h(av_pct($it['discount'])) : '' ?>" placeholder="<?= h(av_pct($pr['inherited_discount'])) ?>" title="Пустое поле — скидка <?= h($pr['inherited_from']) ?>" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div>
          <div class="av-pc av-pc-total"><span>Цена на Авито</span><output data-avito-total><?= $pr['price'] !== null ? h(av_rub($pr['price'])) : '—' ?></output></div>
        </div>
        <p class="a-hint">WB · <?= h($pr['wb_basis']) ?><?php if ($pr['wb'] === null): ?>. Проверьте номер WB и <a href="/admin/products/mp">результат обновления цен</a>.<?php endif; ?></p>
        <label class="av-inline-field">Своя цена, ₽<input name="price_fixed" inputmode="numeric" value="<?= $it['price_fixed'] ? (int)$it['price_fixed'] : '' ?>" placeholder="Автоматически от WB"></label>
        <small class="av-inline-hint">Пустая скидка — <?= h($pr['inherited_from']) ?>. Своя цена имеет приоритет.</small>
      </section>
      <section class="av-inline-group" aria-label="Название объявления">
        <h3>Объявление</h3>
        <label class="av-inline-field">Название на Авито · до 50 знаков<input name="title" maxlength="50" value="<?= h((string)$it['title']) ?>" placeholder="<?= h($row['default_title'] ?? avito_title($p, ['title' => null] + $it)) ?>"></label>
        <small class="av-inline-hint">Пустое поле — название из каталога.</small>
        <div class="av-row-links"><a class="a-btn a-btn-tone a-tone-sky a-btn-sm" href="/admin/avito/preview/<?= $id ?>">Предпросмотр</a><a class="a-btn a-btn-tone a-tone-sky a-btn-sm" href="/admin/products/<?= $id ?>">Карточка товара</a></div>
        <div class="av-save-row"><button class="a-btn a-btn-tone a-tone-mint a-btn-sm" type="submit" data-avito-save>Сохранить объявление</button><small class="av-row-msg" role="status" aria-live="polite" data-avito-msg></small></div>
      </section>
      </form>
    </dialog>
  </li>
  <?php return (string)ob_get_clean();
}

/* ================= действия ================= */
if ($sub === 'act') {
  if (!a_require_post()) redirect('/admin/avito');
  $act = (!empty($_POST['publish_selected']) || !empty($_POST['publish_catalog'])) ? 'publish' : (string)($_POST['act'] ?? '');
  $msg = ''; $kind = 'ok';
  try {
    if (in_array($act, ['bulk','publish'],true) && isset($_POST['selection'])) {
      $raw = (string)$_POST['selection'];
      if ($raw !== '' && !preg_match('~^[1-9][0-9]*(?:,[1-9][0-9]*)*+$~D',$raw)) throw new DomainException('Некорректный список товаров.');
      if ($raw !== '' || !isset($_POST['ids'])) $_POST['ids'] = $raw === '' ? [] : explode(',', $raw);
      $_POST['scope'] = !empty($_POST['publish_catalog']) ? 'all' : 'selected';
    }
    switch ($act) {
      case 'row': {
        $id = (int)($_POST['id'] ?? 0);
        if (!q_val('SELECT id FROM products WHERE id=?', [$id])) throw new DomainException('Товар не найден — обновите страницу.');
        $cur = avito_items([$id])[$id];
        $disc = avito_discount_value($_POST['discount'] ?? '');
        $fixed = trim(num_clean((string)($_POST['price_fixed'] ?? '')));
        if ($fixed !== '' && (!ctype_digit($fixed) || (int)$fixed < 1 || (int)$fixed > 10000000)) throw new DomainException('Своя цена — целое число рублей.');
        $title = trim(preg_replace('~\s+~u', ' ', (string)($_POST['title'] ?? '')));
        if (mb_strlen($title) > AVITO_TITLE_MAX) throw new DomainException('Название на Авито — до 50 знаков.');
        $test = (int)$cur['test']; $excluded = (int)$cur['excluded'];
        q('UPDATE avito_items SET discount=?, price_fixed=?, title=?, test=?, excluded=? WHERE product_id=?', [$disc, $fixed === '' ? null : (int)$fixed, $title === '' ? null : $title, $test, $excluded, $id]);
        $msg = 'Сохранено.';
        avito_touch();
        if ($ajax) {
          $cat = admin_avito_list();
          json_out(['ok' => true, 'msg' => $msg, 'ready' => !$cat[$id]['problems'] && $cat[$id]['base_reason']==='', 'html' => av_row($cat[$id], categories_all(false), (string)preg_replace('~#.*$~', '', $back()))]);
        }
        break;
      }
      case 'bulk': {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (($_POST['scope'] ?? '') === 'all') throw new DomainException('Для массового изменения цен или снятия выберите отмеченные товары или все по фильтру.');
        if (($_POST['scope'] ?? '') === 'filter') $ids = array_map('intval', explode(',', (string)($_POST['filter_ids'] ?? '')));
        $ids = array_values(array_unique(array_filter($ids)));
        $op = (string)($_POST['op'] ?? '');
        if ($op === 'document_confirm') {
          if (!is_owner() || ($_POST['scope'] ?? '') !== 'selected' || ($_POST['document_attestation'] ?? '') !== '1') {
            throw new DomainException('Владелец должен отметить конкретные товары и подтвердить, что остальные документы не требуются.');
          }
          $expected = json_decode((string)($_POST['doc_snapshot'] ?? ''),true);
          if (!is_array($expected) || !$expected || array_diff(array_keys($expected), $ids)) {
            throw new DomainException('Обновите список и выберите товары для подтверждения.');
          }
          $n = avito_save_documents_confirmation(array_keys($expected), (int)admin_user()['id'], true, $expected);
          $_SESSION['av_restore_'.shop_id('avito')] = implode(',', $ids);
          $msg = 'Подтверждение сохранено для '.$n.' из '.count($ids).' выбранных. Чтобы обновить объявления сейчас, отправьте их на Авито.';
          break;
        }
        if (!$ids) throw new DomainException('Отметьте товары галочками или выберите «Все по фильтру».');
        avito_items($ids);
        $in = implode(',', $ids); $n = count($ids);
        switch ($op) {
          case 'exclude': q("UPDATE avito_items SET excluded=1 WHERE product_id IN ($in)"); $msg = 'Не выгружаются на Авито: ' . $n . '.'; break;
          case 'include': q("UPDATE avito_items SET excluded=0,test=1 WHERE product_id IN ($in)"); $msg = 'Снова выгружаются: ' . $n . '.'; break;
          case 'discount':
            $d = avito_discount_value($_POST['discount'] ?? '');
            if ($d === null) throw new DomainException('Укажите скидку.');
            q("UPDATE avito_items SET discount=? WHERE product_id IN ($in)", [$d]);
            $msg = 'Скидка ' . av_pct($d) . ' % задана для ' . $n . ' ' . plural($n, 'товара', 'товаров', 'товаров') . '.';
            break;
          case 'discount_reset': q("UPDATE avito_items SET discount=NULL WHERE product_id IN ($in)"); $msg = 'Своя скидка снята — действует скидка категории или общая.'; break;
          case 'price_reset': q("UPDATE avito_items SET price_fixed=NULL, title=NULL WHERE product_id IN ($in)"); $msg = 'Своя цена и название сняты — цена считается от WB.'; break;
          default: throw new DomainException('Выберите действие.');
        }
        avito_touch();
        break;
      }
      case 'publish':
      case 'upload':
        if ($act==='publish') {
          $scope=(string)($_POST['scope']??'selected');
          $ids=$scope==='all' ? array_keys(array_filter(avito_catalog(),fn($r)=>empty($r['item']['excluded']))) : ($scope==='filter' ? explode(',',(string)($_POST['filter_ids']??'')) : (array)($_POST['ids']??[]));
          $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));
          if (!$ids) throw new DomainException('Отметьте товары или выберите все по фильтру.');
          // Отправить всё сейчас ≠ автоматически добавлять будущие товары.
          $plan=avito_select_publish($ids,false);
          $msg='Выбрано '.count($ids).'. Готовы к выгрузке '.count($plan['add']).'. Пропущено '.count($plan['skip']).'. ';
        }
        avito_catalog_reset(); $f=avito_feed_build();
        ($GLOBALS['avito_progress'])('Запрашиваем загрузку у Авито');
        $result=avito_send_notice($f); setting_save('avito_send_result',$result+['at'=>now(),'count'=>$f['count']]);
        $msg.='В файле: '.$f['count'].'. '.$result['message']; $kind=$result['state']==='accepted'?'ok':'warn';
        break;
      case 'auto_enable':
        if(!is_owner())throw new DomainException('Настройка доступна владельцу.');
        avito_settings_save(['mode'=>'all','enabled'=>true]); avito_catalog_reset();
        $f=avito_feed_build(); $msg='Автопубликация новых готовых товаров включена на сайте. В файле: '.$f['count'].'. ';
        if(!setting_raw('avito_profile') && !avito_configured()) { $kind='warn'; $msg.='Подключите источник в настройках Авито.'; break; }
        if(!avito_configured()) { $kind='warn'; $msg.='Включите расписание в кабинете Авито; без API-ключей сайт не может подтвердить его.'; break; }
        try {
          $state=avito_verify_source();
          if($state['state']!=='verified') throw new DomainException('Ссылка или расписание не подтверждены. '.$state['message']);
          avito_profile_connect(false);
          $state=avito_verify_source();
          if($state['state']!=='verified'||empty($state['enabled'])) throw new DomainException('Авито не подтвердил включённое расписание. '.$state['message']);
          $msg.='Авито подтвердил активное расписание.';
        } catch(Throwable $e){$kind='warn';$msg.='Расписание не подтверждено Авито: '.avito_human_error($e).'. Проверьте расписание в кабинете Авито.';}
        break;
      case 'verify_source':
        $res=avito_verify_source();$msg=$res['message'];$kind=$res['state']==='verified'&&!empty($res['enabled'])?'ok':'warn';break;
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
        else { $msg = 'Статусы обновлены: ' . av_n($r['items'], 'объявление', 'объявления', 'объявлений') . '.'; if(!empty($r['live_error']) || !empty($r['report_error'])) { $msg.=' Часть данных недоступна: '.($r['live_error']??'').' '.($r['report_error']??'');$kind='warn'; } }
        break;
      case 'rebuild':
        $f = avito_feed_build();
        $msg = 'Файл пересобран: ' . av_n($f['count'], 'объявление', 'объявления', 'объявлений') . '.';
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
    if (in_array($act,['publish','upload'],true)) setting_save('avito_send_result',['state'=>'failed','message'=>$msg,'at'=>now()]);
    if (!$e instanceof DomainException && !$e instanceof AvitoError) log_err('avito admin: ' . $e->getMessage());
    if ($ajax) json_out(['ok' => false, 'msg' => $msg], $e instanceof DomainException ? 200 : 500);
  }
  if ($ajax) json_out(['ok' => true, 'msg' => $msg]);
  flash(h($msg), $kind);
  redirect($back());
}

/* ================= файл (просмотр) ================= */
if ($sub === 'feed') {
  $file = avito_feed_file();
  while (ob_get_level()) ob_end_clean();
  private_headers();
  header('Content-Type: ' . (isset($_GET['download']) ? 'application/xml' : 'text/plain') . '; charset=utf-8');
  if (isset($_GET['download'])) header('Content-Disposition: attachment; filename="avito-avto-m.xml"');
  readfile($file);
  exit;
}

/* ================= коды товара ================= */
if ($sub === 'codes') {
  $products = products_all(true); $cats = categories_all(false);
  $sources = mp_product_sources(array_keys($products));
  foreach ($products as $id => &$product) $product['_mp_sources'] = $sources[$id] ?? [];
  unset($product);
  $saved = (array)(setting_raw('avito_product_codes') ?: []);
  if (isset($_GET['download'])) {
    while (ob_get_level()) ob_end_clean();
    private_headers(); header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avito-product-codes.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['id','sku','TNVED','OKPD2'], ';', '"', '');
    foreach ($products as $id => $p) {
      $pair = avito_codes($p)['pair'];
      // Защита от выполнения формул в таблицах; импорт сверяет исходный SKU.
      $sku = (string)$p['sku']; if (preg_match('~^[=+@\-\t\r]~', $sku)) $sku = "'" . $sku;
      fputcsv($out, [(int)$id,$sku,$pair['TNVED'] ?? '',$pair['OKPD2'] ?? ''], ';', '"', '');
    }
    fclose($out); exit;
  }
  if (a_require_post()) {
    if (!is_owner()) { flash('Коды товара может подтверждать владелец.', 'err'); redirect('/admin/avito/codes'); }
    try {
      $op = (string)($_POST['op'] ?? ''); $changes = [];
      if ($op === 'import') {
        $f = $_FILES['codes_csv'] ?? [];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($f['size'] ?? 0) > 4000000 || !is_uploaded_file($f['tmp_name'])) throw new DomainException('Выберите CSV до 4 МБ.');
        $fp = fopen($f['tmp_name'], 'r'); if (!$fp) throw new DomainException('Не удалось прочитать CSV.');
        try {
          $header = fgetcsv($fp, 0, ';', '"', ''); if (!$header) throw new DomainException('Пустой CSV.');
          $header[0] = preg_replace('~^\xEF\xBB\xBF~', '', $header[0]);
          if ($header !== ['id','sku','TNVED','OKPD2']) throw new DomainException('Нужен шаблон из этого раздела: id;sku;TNVED;OKPD2 (UTF-8).');
          $line = 1; $seen = [];
          while (($v = fgetcsv($fp, 0, ';', '"', '')) !== false) {
            $line++; if ($line > 50001) throw new DomainException('Слишком много строк.');
            if ($v === [null]) continue;
            if (count($v) !== 4 || !ctype_digit($v[0])) throw new DomainException('Строка ' . $line . ': неверный формат.');
            $id = (int)$v[0]; $sku = (string)($products[$id]['sku'] ?? '');
            if (!isset($products[$id]) || ($v[1] !== $sku && !(preg_match('~^[=+@\-\t\r]~', $sku) && $v[1] === "'" . $sku))) throw new DomainException('Строка ' . $line . ': ID и артикул не совпадают с каталогом.');
            if (isset($seen[$id])) throw new DomainException('Строка ' . $line . ': повтор товара.');
            $seen[$id] = true;
            try { $pair = avito_code_pair($v[2], $v[3]); } catch (DomainException $e) { throw new DomainException('Строка ' . $line . ': ' . $e->getMessage()); }
            if ($pair) $changes[$id] = $pair + ['sku' => $sku]; // пустая строка ничего не стирает
          }
        } finally { fclose($fp); }
      } elseif ($op === 'set' || $op === 'clear') {
        $ids = array_unique(array_map('intval', (array)($_POST['ids'] ?? [])));
        if ($op==='set' && !empty($_POST['all_filtered'])) {
          $filterCat=(int)($_GET['cat']??0); $filterQ=mb_strtolower(trim(mb_substr((string)($_GET['q']??''),0,100))); $filterMissing=!empty($_GET['missing']);
          if(!$filterCat)throw new DomainException('Для массового назначения выберите конкретную категорию.');
          $ids=[]; foreach($products as $id=>$p) {
            if((int)$p['category_id']!==$filterCat)continue;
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
      if (!$changes) throw new DomainException('Нет заполненных пар для сохранения.');
      // Не меняем карточки витрины, цены, идентификаторы объявлений и настройки профиля.
      foreach ($changes as $id => $pair) { if ($pair === null) unset($saved[$id]); else $saved[$id] = $pair; }
      setting_save('avito_product_codes', $saved); avito_touch();
      avito_log('Коды товара: изменено ' . count($changes) . ' позиций.');
      flash('Сохранено позиций: ' . count($changes) . '. XML обновится при следующем запросе.');
    } catch (Throwable $e) { flash(h($e instanceof DomainException ? $e->getMessage() : 'Не удалось сохранить коды.'), 'err'); }
    $returnId = (int)($_POST['return_preview'] ?? 0);
    if ($returnId > 0 && isset($products[$returnId])) redirect('/admin/avito/preview/' . $returnId . '#av-product-codes');
    $query = http_build_query(['q' => mb_substr((string)($_GET['q'] ?? ''),0,100), 'cat' => (int)($_GET['cat'] ?? 0), 'missing' => (int)($_GET['missing'] ?? 0), 'page' => max(1,(int)($_GET['page'] ?? 1))]);
    redirect('/admin/avito/codes?' . $query);
  }
  $q = mb_strtolower(mb_substr(trim((string)($_GET['q'] ?? '')),0,100)); $catId = (int)($_GET['cat'] ?? 0); $missing = !empty($_GET['missing']);
  $rows = []; $complete = 0; $incomplete = 0;
  foreach ($products as $id => $p) {
    $code = avito_codes($p); if ($p['published']) { if ($code['pair']) $complete++; else $incomplete++; }
    if ($catId && $catId !== (int)$p['category_id']) continue;
    if ($q !== '' && !str_contains(mb_strtolower($p['name'] . ' ' . $p['sku']), $q)) continue;
    if ($missing && $code['pair']) continue;
    $rows[$id] = [$p, $code];
  }
  $pages = max(1,(int)ceil(count($rows)/50)); $page = max(1,min($pages,(int)($_GET['page'] ?? 1)));
  $href = fn($n) => '/admin/avito/codes?' . http_build_query(['q'=>$q,'cat'=>$catId,'missing'=>(int)$missing,'page'=>$n]);
  a_head('Авито · Коды товара', '/avito'); ?>
  <div class="a-page-head"><div><h1>Коды товара</h1><p class="a-muted">ТН ВЭД и ОКПД 2 для автозагрузки Авито</p></div><div class="a-head-btns"><a class="a-btn a-btn-soft" href="/admin/avito/codes?download=1">Скачать CSV</a></div></div>
  <?= av_tabs('/codes') ?>
  <section class="a-card"><h2>Проверка каталога</h2><p>У опубликованных на сайте товаров: заполнена пара кодов — <b><?= $complete ?></b>; отсутствует или неполная — <b><?= $incomplete ?></b>.</p><p class="a-muted">Коды из характеристик и явно подписанных полей карточки подставляются автоматически, если заполнены оба поля. Подтверждённая вручную пара важнее. Проверяется формат, а не соответствие классификатору. Код нужно сверить с документами поставщика и допустимой парой в Авито. Новые товары без кодов не отправляются. Ранее отправленные остаются в XML, чтобы не снять их случайно; Авито может скрыть их до заполнения кодов.</p></section>
  <?php if (is_owner()): ?><section class="a-card"><h2>Массовый импорт</h2><p class="a-muted">Скачайте CSV, заполните TNVED и OKPD2. При открытии в Excel задайте тип столбцов «Текст», чтобы не потерять нули и не изменить артикулы. Сохраните UTF-8 с разделителем «;». Не меняйте ID и артикул. Пустые пары пропускаются. Если есть ошибка, не сохраняется ни одна строка.</p><form method="post" action="<?= h($href($page)) ?>" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="op" value="import"><label class="a-lbl">CSV <input type="file" name="codes_csv" accept=".csv,text/csv" required></label><p><label><input type="checkbox" name="confirmed" value="1" required> Проверил коды и допустимость пары для каждого товара</label></p><button class="a-btn a-btn-primary" type="submit">Импортировать коды</button></form></section><?php endif; ?>
  <form class="a-filters av-filters" method="get" action="/admin/avito/codes"><label class="a-search"><?= a_icon('search') ?><input type="search" name="q" placeholder="Артикул или название" value="<?= h($q) ?>"></label><select name="cat"><option value="0">Все категории</option><?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $catId === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select><label class="av-chk"><input type="checkbox" name="missing" value="1"<?= $missing ? ' checked' : '' ?>> Без кодов</label><button class="a-btn a-btn-primary">Показать</button></form>
  <form class="a-card" method="post" action="<?= h($href($page)) ?>"><?= csrf_field() ?>
    <?php if (is_owner()): ?><h2>Коды выбранных товаров</h2><p class="a-muted">Отметьте только товары с одинаковой, проверенной парой кодов. Для разных деталей используйте CSV.</p><div class="av-checks"><label>ТН ВЭД <input type="text" name="tnved" inputmode="numeric" maxlength="10" placeholder="10 цифр"></label><label>ОКПД 2 <input type="text" name="okpd2" maxlength="20" placeholder="00.00.00.000"></label></div><p><label><input type="checkbox" name="confirmed" value="1"> Проверил соответствие кодов выбранным товарам</label></p><?php if($catId): ?><p><label><input type="checkbox" name="all_filtered" value="1"> Применить ко всем <?= count($rows) ?> товарам по текущему фильтру (не только на этой странице)</label></p><?php endif; ?><div class="av-btns"><button class="a-btn a-btn-primary" type="submit" name="op" value="set">Применить к отмеченным</button><button class="a-btn a-btn-soft" type="submit" name="op" value="clear" data-confirm="Удалить ручные коды у отмеченных товаров? Будут использоваться характеристики товара.">Сбросить ручные коды</button></div><?php endif; ?>
    <div style="overflow-x:auto"><table class="a-table a-table-compact"><thead><tr><th>Выбор</th><th>Товар</th><th>ТН ВЭД</th><th>ОКПД 2</th><th>Источник</th></tr></thead><tbody>
    <?php foreach (array_slice($rows,($page-1)*50,50,true) as $id => [$p,$code]): ?><tr><td><?php if (is_owner()): ?><input type="checkbox" name="ids[]" value="<?= (int)$id ?>" aria-label="Выбрать <?= h($p['sku']) ?>"><?php endif; ?></td><td><a href="/admin/avito/preview/<?= (int)$id ?>"><?= h($p['name']) ?></a><br><small><?= h($p['sku']) ?></small></td><td><?= h($code['pair']['TNVED'] ?? '—') ?></td><td><?= h($code['pair']['OKPD2'] ?? '—') ?></td><td><?= h($code['source']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><p class="a-muted">Найдено: <?= count($rows) ?> · Страница <?= $page ?> из <?= $pages ?></p><div class="av-btns"><?php if ($page>1): ?><a class="a-btn a-btn-soft" href="<?= h($href($page-1)) ?>">Назад</a><?php endif; ?><?php if ($page<$pages): ?><a class="a-btn a-btn-soft" href="<?= h($href($page+1)) ?>">Далее</a><?php endif; ?></div>
  </form><?php a_foot(); return;
}

/* ================= проверка всего каталога ================= */
if ($sub === 'audit') {
  @set_time_limit(120);
  @ini_set('memory_limit', '512M');
  if (isset($_GET['download']) && session_status()===PHP_SESSION_ACTIVE) session_write_close();
  $catalog = isset($_GET['download']) ? avito_catalog(null, false, true) : admin_avito_list();
  $cats = categories_all(false);
  $rules = avito_cat_rules();
  $classificationTags = $documentTags = [];
  $counts = ['all'=>count($catalog),'published'=>0,'oem'=>0,'no_oem'=>0,'codes'=>0,'missing_codes'=>0,'ready'=>0,'blocked'=>0,'warnings'=>0,'removed_oem'=>0,'schema'=>0];
  $filter = (string)($_GET['filter'] ?? 'all');
  $query = trim(mb_substr((string)($_GET['q'] ?? ''),0,100));
  $catId = (int)($_GET['cat'] ?? 0);
  $rows = [];
  foreach ($catalog as $id=>$row) {
    $p = $row['p']; $ad = $row['ad'];
    $published = !empty($p['published']);
    $hasOem = !empty($row['oem_info']['original']);
    $slug = (string)($rules[(int)$p['category_id']]['leaf'] ?? '');
    $tags = $classificationTags[$slug] ??= avito_schema_classification_tags(avito_schema_fields($slug));
    $row['xml_codes'] = array_intersect_key($ad, ['TNVED' => true, 'OKPD2' => true]);
    foreach ($tags as $tag => $kind) if (isset($ad[$tag])) $row['xml_codes'][$kind] = $ad[$tag];
    $hasCodes = !empty($row['xml_codes']['TNVED']) && !empty($row['xml_codes']['OKPD2']);
    $eligible = in_array($row['reason'], ['', 'Не выбрано для выгрузки'], true);
    if ($published) {
      $counts['published']++;
      $counts[$hasOem ? 'oem' : 'no_oem']++;
      $counts[$hasCodes ? 'codes' : 'missing_codes']++;
      if ($eligible) $counts[!empty($row['schema_missing']) ? 'schema' : ($row['problems'] ? 'blocked' : 'ready')]++;
      if ($row['warnings']) $counts['warnings']++;
    }
    if (avito_oem_guard_count([$row])) $counts['removed_oem']++;
    if ($catId && $catId !== (int)$p['category_id']) continue;
    if ($query !== '' && mb_stripos(implode(' ', [$p['sku'], $p['name'], $ad['OEM'] ?? '', implode(' ', $row['oem_info']['candidates'] ?? [])]), $query) === false) continue;
    if (!match ($filter) {
      'missing_oem' => $published && !$hasOem, 'missing_codes' => $published && !$hasCodes,
      'blocked' => $eligible && empty($row['schema_missing']) && (bool)$row['problems'],
      'schema' => $eligible && !empty($row['schema_missing']), 'warnings' => $published && (bool)$row['warnings'],
      'previous_feed' => avito_oem_guard_count([$row]) > 0, 'ready' => $eligible && !$row['problems'], default=>true,
    }) continue;
    $rows[$id] = $row;
  }
  if (isset($_GET['download'])) {
    $tagsById = [];
    foreach ($rows as $row) {
      $p = $row['p'];
      $slug = (string)($rules[(int)$p['category_id']]['leaf'] ?? '');
      $docs = $documentTags[$slug] ??= avito_schema_document_tags(avito_schema_fields($slug));
      $tagsById[$row['item']['ad_id']] = ($classificationTags[$slug] ?? []) + $docs + [
        'TNVED' => 'TNVED', 'OKPD2' => 'OKPD2', 'Certificate' => 'Certificate', 'Declaration' => 'Declaration',
        'NoDocuments' => 'NoDocuments', 'MarkingCode' => 'Marking', 'ProductMarkingCode' => 'Marking',
      ];
    }
    $savedXml = avito_audit_saved_xml(shop_av_path('avito-feed.xml'), $tagsById);
    $savedAt = setting_raw('avito_feed')['at'] ?? '';
    $json = static fn($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    while (ob_get_level()) ob_end_clean();
    private_headers(); header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avito-catalog-audit.csv"');
    $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['ID товара','Артикул','Категория','На сайте','ID объявления','В предыдущем XML','В текущем расчёте','Причина отбора','Заголовок','OEM','Источник OEM','Найденные номера','Бренд','Страна','ТН ВЭД','ОКПД 2','Цена','Наличие','Вес, кг','Длина, см','Ширина, см','Высота, см','Фото','Совместимые авто','Описание','Ошибки','Предупреждения','Статус Авито','Источник описания','Удалено фрагментов','Исходное описание','Состояние','Вид объявления','Раздел Авито','Уточнение раздела','Способ связи','Адрес','Доставка','Оригинальность','НДС','Оплата размещения','Номер оригинала из карточки','Номер сертификата','Номер декларации','Все поля XML (JSON)','Wildberries · данные API (JSON)','Ozon · данные API (JSON)','Яндекс Маркет · данные API (JSON)',
      'Коды на карточке сайта (JSON)','Разрешительные документы на сайте (JSON)','Есть в сохранённом XML',
      'Сохранённый XML · коды и документы (JSON)','Дата сохранённого XML','Последние сообщения Авито (JSON)','Дата статуса Авито','Номер WB','Базовая цена WB','Источник цены WB'],';', '"','');
    $safe = fn($v) => preg_match('~^[\s\x{FEFF}]*[=+@\-]|^[\t\r\n]~u',(string)$v) ? "'".(string)$v : (string)$v;
    foreach ($rows as $id=>$row) {
      $p=$row['p'];$ad=$row['ad'];$o=$row['oem_info'];
      $tags = $tagsById[$ad['Id']] ?? [];
      $documentValues = static fn($kind) => implode(', ', array_intersect_key($ad, array_filter($tags, static fn($tagKind) => $tagKind === $kind)));
      $v=[$id,$p['sku'],$cats[$p['category_id']]['name']??'',!empty($p['published'])?'Да':'Нет',$ad['Id']??'',!empty($row['item']['in_feed'])?'Да':'Нет',$row['in_feed']?'Да':'Нет',$row['reason'],$ad['Title']??'', $o['original']??'', $o['source'],implode(', ',$o['candidates']),$ad['Brand']??'',$ad['CountryExpedition']??'',$row['xml_codes']['TNVED']??'',$row['xml_codes']['OKPD2']??'',$ad['Price']??'',$ad['Availability']??'',$ad['WeightForDelivery']??'',$ad['LengthForDelivery']??'',$ad['WidthForDelivery']??'',$ad['HeightForDelivery']??'',count($ad['Images']??[]),implode('; ',array_map(fn($c)=>implode(' ',$c),$ad['CompatibleCars']??[])),$ad['Description']??'',implode('; ',$row['problems']),implode('; ',$row['warnings']),avito_status($row)['label'],avito_description_info($p)['source'],avito_description_info($p)['removed'],$p['description']??'',$ad['Condition']??'',$ad['AdType']??'',$ad['SparePartType']??'',implode('; ',array_intersect_key($ad,array_flip(['BodySparePartType','EngineSparePartType','TransmissionSparePartType']))),$ad['ContactMethod']??'',$ad['Address']??'',implode('; ',$ad['Delivery']??[]),$ad['Originality']??'',$ad['NDS']??'',$ad['ListingFee']??'',$o['original']??'',$documentValues('Certificate'),$documentValues('Declaration'),json_encode($ad,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)];
      $sources = avito_product_sources($p);
      foreach (['wb', 'ozon', 'ymarket'] as $market) {
        $facts = $sources[$market] ?? [];
        $v[] = $facts ? $json(array_intersect_key($facts, array_flip(['codes','documents','attributes_complete',
          'documents_complete','wb_exclude_documents','fetched_at','offer_code','payload_sections']))) : '';
      }
      $visibleCodes = array_intersect_key(product_public_specs($p), array_flip(['trade-tnved', 'trade-okpd2', 'trade-ean']));
      $saved = $savedXml[$ad['Id']] ?? null;
      array_push($v, $p['published'] ? $json($visibleCodes) : '',
        $p['published'] ? $json(product_public_documents($p)) : '',
        $savedXml === null ? 'XML недоступен' : ($saved === null ? 'Нет' : 'Да'), $saved === null ? '' : $json($saved),
        $savedXml === null ? '' : $savedAt, $row['item']['messages'] ?? '', $row['item']['status_at'] ?? '',
        mp_wb_product_nm($p), $row['price']['wb'] ?? '', $row['price']['wb_basis'] ?? '');
      fputcsv($out,array_map($safe,$v),';','"','');
    }
    fclose($out);exit;
  }
  $filters=['all'=>'Все товары','missing_oem'=>'Без OEM','missing_codes'=>'Без кодов товара','blocked'=>'Нужны данные товара','schema'=>'Ожидают схему Авито','warnings'=>'С предупреждениями','previous_feed'=>'Были в файле, теперь с ошибками','ready'=>'Готовы по локальной проверке'];
  $filter=isset($filters[$filter])?$filter:'all'; $pages=max(1,(int)ceil(count($rows)/50));$page=max(1,min($pages,(int)($_GET['page']??1)));
  $params=['filter'=>$filter,'q'=>$query,'cat'=>$catId];
  $href=fn($n)=>'/admin/avito/audit?'.http_build_query($params+['page'=>$n]);
  a_head('Авито · Проверка каталога','/avito'); ?>
  <div class="a-page-head"><div><h1>Проверка каталога</h1><p class="a-muted">Полный расчёт по рабочей базе · версия <?= h(APP_VERSION) ?></p></div><div class="a-head-btns"><a class="a-btn a-btn-primary" href="/admin/avito/audit?download=1">Скачать полный CSV</a></div></div>
  <?= av_tabs('/audit') ?>
  <nav class="a-product-statuses av-statuses" aria-label="Результат проверки" data-avito-audit-statuses>
    <?php foreach (['ready' => 'Готовы к XML', 'blocked' => 'Нужны данные', 'schema' => 'Ожидают схему'] as $key => $label): ?>
      <a class="a-btn a-btn-soft" data-avito-audit-link href="<?= h('/admin/avito/audit?' . http_build_query(['filter' => $key, 'q' => $query, 'cat' => $catId])) ?>"<?= $filter === $key ? ' aria-current="true"' : '' ?>><?= h($label) ?> <b><?= $counts[$key] ?></b></a>
    <?php endforeach; ?>
  </nav>
  <?php if ($counts['schema']): ?><p class="a-hint">Загрузите поля разделов в <a href="/admin/avito/categories">«Категориях»</a>, чтобы проверить эти товары.</p><?php endif; ?>
  <?php if ($counts['removed_oem']): ?><p class="a-hint">Для <?= $counts['removed_oem'] ?> ранее отправленных товаров используется прежняя запись XML, если она доступна.</p><?php endif; ?>
  <form class="a-filters av-filters" action="/admin/avito/audit" method="get" data-avito-audit-filters><label class="a-search"><?= a_icon('search') ?><input type="search" name="q" placeholder="Артикул, OEM, название" value="<?= h($query) ?>"></label><select name="filter"><?php foreach($filters as $k=>$label): ?><option value="<?= h($k) ?>"<?= $filter===$k?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select><select name="cat"><option value="0">Все категории</option><?php foreach(av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $catId===(int)$c['id']?' selected':'' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select><button class="a-btn a-btn-primary">Показать</button><a class="a-btn a-btn-soft" data-avito-audit-csv href="<?= h('/admin/avito/audit?'.http_build_query($params+['download'=>1])) ?>">CSV по фильтру</a></form>
  <p class="av-filter-feedback a-muted" role="status" data-avito-audit-feedback></p>
  <section class="a-card" data-avito-audit-results><div style="overflow-x:auto"><table class="a-table a-table-compact"><thead><tr><th>Товар</th><th>OEM и источник</th><th>Коды</th><th>Результат проверки</th></tr></thead><tbody>
  <?php foreach (array_slice($rows, ($page - 1) * 50, 50, true) as $id => $row): $ad = $row['ad']; $p = $row['p']; ?>
    <tr>
      <td><a href="/admin/avito/preview/<?= (int)$id ?>"><?= h($ad['Title'] ?? $p['name']) ?></a><br><small><?= h($p['sku']) ?></small></td>
      <td><?= h($row['oem_info']['original'] ?: '—') ?><br><small><?= h($row['oem_info']['source']) ?></small></td>
      <td><?= h($row['xml_codes']['TNVED'] ?? '—') ?><br><?= h($row['xml_codes']['OKPD2'] ?? '—') ?></td>
      <td class="av-audit-result">
        <?php if (!empty($row['schema_missing'])): ?>
          <span class="a-pill a-pill-warn">Ожидает схему</span>
        <?php elseif ($row['problems']): ?>
          <span class="a-pill a-pill-warn">Нужны данные</span>
          <p><?= h($row['problems'][0]) ?></p>
        <?php elseif ($row['reason'] && $row['reason'] !== 'Не выбрано для выгрузки'): ?>
          <span class="a-pill a-pill-gray">Вне выгрузки</span><p><?= h($row['reason']) ?></p>
        <?php else: ?>
          <span class="a-pill a-pill-ok">Готово к XML</span>
        <?php endif; ?>
        <a href="/admin/avito/preview/<?= (int)$id ?>#av-issues">Подробности</a>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div><p class="a-muted">Найдено: <?= count($rows) ?> · Страница <?= $page ?> из <?= $pages ?></p><div class="av-btns"><?php if($page>1):?><a class="a-btn a-btn-soft" data-avito-audit-link href="<?= h($href($page-1)) ?>">Назад</a><?php endif;?><?php if($page<$pages):?><a class="a-btn a-btn-soft" data-avito-audit-link href="<?= h($href($page+1)) ?>">Далее</a><?php endif;?></div></section>
  <?php a_foot();return;
}

/* ================= предпросмотр объявления ================= */
if ($sub === 'preview') {
  $id = (int)($a[2] ?? 0);
  $cat = avito_catalog(null, false, true);
  if (!isset($cat[$id])) { http_response_code(404); a_head('Не найдено', '/avito'); echo '<div class="a-card"><h1>Товар не найден</h1><p><a href="/admin/avito">К объявлениям Авито</a></p></div>'; a_foot(); return; }
  $row = $cat[$id]; $ad = $row['ad']; $st = avito_status($row); $p = $row['p'];
  $labels = ['Id' => 'Номер объявления', 'Title' => 'Название', 'Price' => 'Цена', 'Address' => 'Адрес', 'Category' => 'Категория', 'GoodsType' => 'Вид товара', 'ProductType' => 'Тип товара',
    'SparePartType' => 'Раздел', 'EngineSparePartType' => 'Тип детали двигателя', 'BodySparePartType' => 'Тип детали кузова', 'TransmissionSparePartType' => 'Тип детали трансмиссии',
    'Condition' => 'Состояние', 'AdType' => 'Вид объявления', 'Brand' => 'Производитель', 'OEM' => 'Номер детали OEM', 'Originality' => 'Оригинальность', 'TNVED' => 'ТН ВЭД', 'OKPD2' => 'ОКПД 2', 'Certificate'=>'Номер сертификата', 'Declaration'=>'Номер декларации', 'Availability' => 'Доступность', 'CountryExpedition' => 'Страна происхождения',
    'NDS' => 'НДС', 'ContactPhone' => 'Телефон', 'ManagerName' => 'Контактное лицо', 'ContactMethod' => 'Способ связи', 'ListingFee' => 'Оплата размещения',
    'WeightForDelivery' => 'Вес для доставки, кг', 'LengthForDelivery' => 'Длина, см', 'WidthForDelivery' => 'Ширина, см', 'HeightForDelivery' => 'Высота, см'];
  $rule=avito_cat_rules()[(int)$p['category_id']]??[];
  foreach(avito_schema_fields((string)($rule['leaf']??'')) as $field) if(!empty($field['tag'])&&!empty($field['label'])) $labels[$field['tag']]=$field['label'];
  $labels['NoDocuments']='Подтверждение о документах';
  a_head('Авито · ' . $p['sku'], '/avito');
  ?>
  <div class="a-page-head"><div><p class="av-crumbs"><a href="/admin/avito">Авито</a> · предпросмотр объявления</p><h1><?= h($ad['Title'] ?? $p['name']) ?></h1>
    <p class="a-muted"><?= h($p['sku']) ?> · <span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span></p></div>
    <div class="a-head-btns"><a class="a-btn a-btn-soft" href="/admin/products/<?= $id ?>">Карточка товара</a><a class="a-btn a-btn-primary" href="/admin/avito?q=<?= h(rawurlencode($p['sku'])) ?>#av-<?= $id ?>">Цена и выгрузка</a></div></div>
  <div id="av-issues">
  <?php if (!empty($row['schema_missing'])): ?>
    <p class="a-flash a-flash-warn">Карточка ожидает схему Авито. <a href="/admin/avito/categories">Открыть категории</a></p>
  <?php elseif ($row['problems']): ?>
    <section class="a-card">
      <h2>Что мешает выгрузке</h2>
      <ul class="import-results"><?php foreach ($row['problems'] as $issue): ?><li><?= h($issue) ?></li><?php endforeach; ?></ul>
    </section>
  <?php else: ?>
    <p class="a-flash a-flash-ok">Локальная проверка XML пройдена.</p>
  <?php endif; ?>
  <?php if ($st['why'] && in_array($st['k'], ['rejected','hidden'], true)): ?><p class="a-hint"><b>Последний ответ Авито</b> <?= h($st['why']) ?></p><?php endif; ?>
  <?php if ($row['warnings']): ?><details class="a-card">
    <summary>Замечания (<?= count($row['warnings']) ?>)</summary>
    <ul class="import-results"><?php foreach ($row['warnings'] as $issue): ?><li><?= h($issue) ?></li><?php endforeach; ?></ul>
  </details><?php endif; ?>
  </div>
  <?php if ($row['reason']): ?><div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span><?= h($row['reason']) ?></span></div><?php endif; ?>
  <?php $notes=setting_raw('avito_report_notes');$history=$notes['items'][$row['item']['ad_id']]??[];if($history):?><details class="a-card"><summary>Сообщения последнего отчёта Авито (история)</summary><?php foreach($history as $note):?><p><?= h(($note['title']??'').' '.($note['description']??'')) ?></p><?php endforeach;?></details><?php endif;?>
  <?php if (is_owner()): $codes = avito_codes($p); ?>
  <form class="a-card" id="av-product-codes" method="post" action="/admin/avito/codes">
    <div class="a-card-head"><h2>Коды товара</h2><a href="/admin/avito/codes?q=<?= h(rawurlencode($p['sku'])) ?>">Импорт CSV</a></div>
    <?= csrf_field() ?>
    <input type="hidden" name="ids[]" value="<?= $id ?>">
    <input type="hidden" name="return_preview" value="<?= $id ?>">
    <p class="a-muted">Источник: <?= h($codes['source']) ?>. Сверьте коды с документами именно этой детали.</p>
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
      <?php if (!empty($ad['Images'])): ?><ul><?php foreach (array_slice($p['photos'], 0, AVITO_PHOTOS_MAX) as $i => $ph): ?><li><img src="<?= h(img_url($ph, 400)) ?>" alt="Фото <?= $i + 1 ?>"></li><?php endforeach; ?></ul>
      <p class="a-hint">Авито получает фото по ссылкам с сайта в формате JPEG.</p><?php else: ?><p class="a-err">Нет фото — Авито не примет объявление.</p><?php endif; ?>
    </section>
    <section class="a-card"><h2>Поля объявления</h2><p><b>Артикул сайта:</b> <?= h($p['sku']) ?> · <b>OEM оригинала:</b> <?= h($row['oem_info']['original'] ?: 'не найден') ?></p><p><b>Источник номера:</b> <?= h($row['oem_info']['source']) ?></p><?php if(count($row['oem_info']['candidates'])>1):?><p class="a-muted">Другие номера из карточки: <?= h(implode(', ',array_slice($row['oem_info']['candidates'],1))) ?></p><?php endif;?>
      <table class="a-table a-table-compact av-pv-fields"><tbody>
        <?php foreach ($ad as $k => $v): if (in_array($k, ['Images', 'Description', 'CompatibleCars', 'Delivery'], true)) continue; ?>
          <tr><th><?= h($labels[$k] ?? $k) ?></th><td><?= h($k === 'Price' ? av_rub($v) : (is_array($v)?json_encode($v,JSON_UNESCAPED_UNICODE):(string)$v)) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!empty($ad['Delivery'])): ?><tr><th>Доставка</th><td><?= h(implode(', ', $ad['Delivery'])) ?></td></tr><?php endif; ?>
      </tbody></table>
      <?php if (!empty($ad['CompatibleCars'])): ?><h3>Совместимые автомобили</h3><ul class="av-pv-cars"><?php foreach ($ad['CompatibleCars'] as $c): ?><li><?= h($c['Make'] . ' ' . $c['Model'] . ' ' . $c['Generation']) ?></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
    <?php if ($sourcesForPreview = avito_product_sources($p)): ?><div class="a-card av-pv-desc"><?php a_market_product_sources($sourcesForPreview, $id); ?></div><?php endif; ?>
    <section class="a-card av-pv-desc"><p><a href="/admin/avito/codes?q=<?= h(rawurlencode($p['sku'])) ?>">Коды товара: проверить или заполнить</a></p><p class="a-muted">Источник: <?= h(avito_description_info($p)['source']) ?> · найдено рискованных фрагментов в исходном тексте: <?= (int)avito_description_info($p)['removed'] ?></p><h2>Описание <small class="a-muted"><?= mb_strlen((string)($ad['Description'] ?? '')) ?> из <?= AVITO_DESC_MAX ?> знаков</small></h2><div class="av-pv-text"><?= nl2br(h((string)($ad['Description'] ?? ''))) ?></div></section>
  </div>
  <?php
  a_foot();
  return;
}

/* ================= настройки ================= */
if ($sub === 'settings') {
  $err = [];
  $attrCodes = array_column(attributes_all(), 'code');
  if (a_require_post()) {
    if (!is_owner()) { flash('Настройки Авито меняет владелец.', 'err'); redirect('/admin/avito/settings'); }
    $in = $_POST;
    $patch = [];
    $cid = trim(post_plain('client_id'));
    if ($cid !== '' && !preg_match('~^[A-Za-z0-9_-]{6,100}$~', $cid)) $err[] = 'client_id — латинские буквы и цифры, как в кабинете Авито.';
    if ($s['client_id']!=='' && $cid!==$s['client_id']) $err[]='Для другого Client ID создайте отдельный магазин. Так сохранятся объявления прежнего кабинета.';
    if ($cid!=='') foreach(shop_list('avito') as $other=>$name) {
      if ($other===shop_id('avito')) continue;
      $otherId=q_val("SELECT json_extract(value,'$.client_id') FROM settings WHERE key=?",[$other?"shop.$other.avito":"avito"]);
      if ($cid===$otherId || (!$other && cfg('avito_client_id')===$cid)) $err[]='Этот Client ID уже подключён в другом магазине.';
    }
    $patch['client_id'] = $cid;
    $sec = trim(post_plain('client_secret'));
    if ($sec !== '') { if (!preg_match('~^[A-Za-z0-9_-]{10,200}$~', $sec)) $err[] = 'client_secret — латинские буквы и цифры, как в кабинете Авито.'; else $patch['secret'] = avito_secret_enc($sec); }
    $patch['enabled'] = !empty($in['enabled']);
    $patch['auto_trigger'] = !empty($in['auto_trigger']);
    $patch['mode'] = in_array(($in['mode'] ?? ''), ['selected','all'], true) ? (string)$in['mode'] : ($s['mode'] === 'all' ? 'all' : 'selected');
    if ($patch['auto_trigger'] && (!$patch['enabled'] || $patch['mode'] !== 'all')) $err[] = 'Для автоматического запуска включите выгрузку всего каталога.';
    if ($patch['mode'] === 'all' && $s['mode'] !== 'all' && empty($in['confirm_auto_catalog'])) $err[] = 'Подтвердите автоматическое добавление всего каталога — размещение на Авито может быть платным.';
    $iv = (int)($in['interval'] ?? 3); $patch['interval'] = in_array($iv, [1, 2, 3, 4, 6, 8, 12, 24], true) ? $iv : 3;
    foreach (['address' => 256, 'phone' => 40, 'manager' => 40, 'report_email' => 120] as $k => $max) {
      $v = trim(preg_replace('~\s+~u', ' ', (string)($in[$k] ?? '')));
      if (mb_strlen($v) > $max) $err[] = 'Слишком длинное значение: ' . ['address' => 'адрес', 'phone' => 'телефон', 'manager' => 'контактное лицо', 'report_email' => 'почта'][$k] . ' (до ' . $max . ' знаков).';
      $patch[$k] = $v;
    }
    if ($patch['address'] === '') $err[] = 'Укажите адрес — без него Авито не принимает объявления.';
    if ($patch['report_email'] !== '' && !filter_var($patch['report_email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Почта для отчётов Авито указана неверно.';
    if ($patch['phone'] !== '' && strlen(preg_replace('~\D~', '', $patch['phone'])) < 10) $err[] = 'Телефон — с кодом города или оператора.';
    $pick = fn($k, $opts, $def) => in_array((string)($in[$k] ?? ''), $opts, true) ? (string)$in[$k] : $def;
    $patch['contact_method'] = $pick('contact_method', ['По телефону и в сообщениях', 'По телефону', 'В сообщениях'], 'По телефону и в сообщениях');
    $patch['condition'] = $pick('condition', ['Новое', 'Б/у'], 'Новое');
    $patch['ad_type'] = $pick('ad_type', ['Товар приобретен на продажу', 'Товар от производителя'], 'Товар приобретен на продажу');
    $patch['availability'] = $pick('availability', ['auto', 'В наличии', 'Под заказ'], 'auto');
    $patch['no_wb'] = $pick('no_wb', ['skip', 'site'], 'skip');
    $patch['rounding'] = (int)$pick('rounding', ['1', '10', '50', '100'], '1');
    $patch['listing_fee'] = $pick('listing_fee', ['', 'Package', 'PackageBBL', 'BBL'], '');
    $patch['title_mode'] = $pick('title_mode', ['name', 'name_sku', 'brand_name'], 'name');
    $patch['nds'] = $pick('nds', ['attr', '', 'Без НДС', '0', '5', '7', '10', '22'], 'attr');
    $patch['oem_source'] = 'auto';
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
      avito_log('Настройки сохранены' . ($was['mode'] !== $patch['mode'] ? ': режим — ' . ($patch['mode'] === 'all' ? 'весь каталог' : 'выбранные товары') : '') . ($was['enabled'] !== $patch['enabled'] ? ', выгрузка ' . ($patch['enabled'] ? 'включена' : 'выключена') : '') . '.');
      $note = ''; $warn = false;
      $keysChanged = isset($patch['secret']) || $cid !== $was['client_id'];
      if ($keysChanged) {
        delete_avito_token();
        if (avito_configured()) { $r = avito_check(); $note .= $r['error'] ? ' Проверка: ' . $r['error'] : ' Ключи проверены — см. результаты подключения.'; $warn = (bool)$r['error']; }
      }
      if (avito_configured() && setting_raw('avito_profile') && !avito_profile_manual() && ($was['enabled'] !== $patch['enabled'] || (int)$was['interval'] !== $patch['interval'] || $was['mode'] !== $patch['mode'] || $was['report_email'] !== $patch['report_email'])) {
        try { avito_catalog_reset(); avito_profile_connect(false); $note .= ' Профиль Авито обновлён.'; } catch (Throwable $e) { $note .= ' Профиль Авито не обновился: ' . avito_human_error($e); $warn = true; }
      }
      flash(h('Настройки сохранены.' . $note), $warn ? 'warn' : 'ok');
      redirect('/admin/avito/settings');
    }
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
  $oemOpts = ['auto' => 'Автоматически (OEM и номер производителя)'];
  a_head('Авито · Настройки', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Ключи, расписание, цены и как заполняются поля объявления</p></div>
    <?php if ($owner): ?><div class="a-head-btns"><button class="a-btn a-btn-primary" type="submit" form="av-settings">Сохранить</button></div><?php endif; ?></div>
  <?= av_tabs('/settings') ?>
  <?php foreach ($err as $e): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($e) ?></span></div><?php endforeach; ?>
  <?php if (!$owner): ?><div class="a-flash a-flash-warn"><?= a_icon('lock') ?><span>Настройки Авито меняет владелец. Вам доступен просмотр.</span></div><?php endif; ?>
  <nav class="av-subnav" aria-label="Блоки настроек">
    <?php foreach (['av-keys' => 'Подключение', 'av-upload' => 'Выгрузка', 'av-price' => 'Цена', 'av-ad' => 'Объявление', 'av-text' => 'Название и описание', 'av-fields' => 'Поля карточки', 'av-delivery' => 'Доставка', 'av-brands' => 'Бренды' . ($noMatch ? ' · ' . count($noMatch) : ''), 'av-profile' => 'Профиль Авито'] as $id => $t): ?><a href="#<?= $id ?>"><?= h($t) ?></a><?php endforeach; ?>
  </nav>

  <form id="av-check" method="post" action="/admin/avito/act" hidden><?= csrf_field() ?><input type="hidden" name="act" value="check"><input type="hidden" name="back" value="/admin/avito/settings#av-keys"></form>

  <form id="av-settings" method="post" action="/admin/avito/settings" class="av-settings" data-avito-settings data-dirty-guard data-enc-form>
    <?= csrf_field() ?>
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
        <?= a_field('client_secret', 'Секретный ключ (client_secret)', '', ['type' => 'password', 'placeholder' => $s['secret'] ? 'Сохранён — введите новый, чтобы заменить' : 'Вставьте ключ', 'attrs' => ' autocomplete="new-password" spellcheck="false" data-enc' . $dis]) ?>
      </div>
      <?php if (!shop_id('avito') && (cfg('avito_client_id') || cfg('avito_client_secret'))): ?><p class="a-hint"><b>Внимание: используются ключи из app/config.php.</b> Они имеют приоритет над значениями формы. <?php if (!cfg('avito_client_id') || !cfg('avito_client_secret')): ?>В файле задан только один из двух ключей; проверьте, что оба ключа относятся к одному аккаунту.<?php else: ?>Если вы поменяли ключи в админке, они не заменят ключи из файла.<?php endif; ?></p><?php else: ?><p class="a-hint">Источник ключей: настройки админки.</p><?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-soft" type="submit" form="av-check"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('check-circle') ?><span>Проверить ключи</span></button> <button class="a-btn a-btn-ghost" type="submit" form="av-check" name="details" value="1"<?= avito_configured() ? '' : ' disabled' ?>>Диагностика API</button></div>
    </section>

    <section class="a-card" id="av-upload">
      <h2>Автопубликация</h2>
      <?= a_check('enabled', 'Включить расписание публикации', $s['enabled'], 'Для профиля через API управляет расписанием. Если ссылка добавлена через кабинет, включайте и выключайте расписание в самом Авито.') ?>
      <?= a_field('mode', 'Какие товары добавлять автоматически', $s['mode'] === 'all' ? 'all' : 'selected', ['type'=>'select','options'=>['selected'=>'Только выбранные товары','all'=>'Весь каталог — новые товары автоматически'],'attrs'=>$dis,'hint'=>'В режиме всего каталога каждый новый опубликованный товар с заполненными обязательными полями автоматически попадает в XML. Черновики, скрытые, исключённые товары и выключенные категории не добавляются. В выборочном режиме новые товары нужно добавить вручную. Уже отправленные позиции сохраняются.']) ?>
      <?php if ($owner && $s['mode'] !== 'all'): ?><?= a_check('confirm_auto_catalog','Подтверждаю автоматическое добавление всех готовых товаров',false,'Размещение новых объявлений может быть платным. Нужно только при переходе на весь каталог.') ?><?php endif; ?>
      <?php if ($owner): ?>
      <?= a_check('auto_trigger', 'Запрашивать загрузку сразу после появления готовых товаров', $s['auto_trigger'], 'Планировщик отправляет запрос не чаще раза в час. Авито обрабатывает весь файл профиля, включая другие источники, и может списать плату сверх лимита расписания.') ?>
      <?php endif; ?>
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
      <p class="a-muted">Цена на Авито = цена покупателя на Wildberries минус скидка. Скидку можно задать у товара (в списке объявлений), у категории (вкладка «Категории») или общую — здесь. Своя цена у товара важнее скидок.</p>
      <div class="a-grid2">
        <?= a_field('discount', 'Общая скидка от цены WB, %', av_pct($s['discount']), ['type' => 'number', 'attrs' => ' min="0" max="90" step="any" inputmode="decimal" data-avito-demo' . $dis]) ?>
        <?= a_field('rounding', 'Округлять цену вниз до', (string)$s['rounding'], ['type' => 'select', 'options' => ['1' => '1 ₽', '10' => '10 ₽', '50' => '50 ₽', '100' => '100 ₽'], 'attrs' => ' data-avito-demo' . $dis]) ?>
        <?= a_field('no_wb', 'Если у товара нет цены WB', $s['no_wb'], ['type' => 'select', 'options' => ['skip' => 'Не выгружать товар', 'site' => 'Взять цену сайта, включая Ozon и Яндекс Маркет'], 'attrs' => $dis]) ?>
        <?= a_field('min_price', 'Не выгружать дешевле, ₽', $s['min_price'] ? (string)$s['min_price'] : '', ['optional' => true, 'placeholder' => 'Без ограничения', 'attrs' => ' inputmode="numeric"' . $dis]) ?>
      </div>
      <p class="av-demo" data-avito-demo-out aria-live="polite"></p>
    </section>

    <section class="a-card" id="av-ad">
      <h2>Объявление</h2>
      <p class="a-muted">Обязательные поля Авито, которых нет в карточке товара. Одинаковые для всех объявлений.</p>
      <?= a_field('address', 'Адрес', $s['address'], ['required' => true, 'hint' => 'Как на Авито: город, улица, дом. Покупатели видят его на карте.', 'attrs' => $dis]) ?>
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
      <?= a_field('title_mode', 'Название объявления', $s['title_mode'], ['type' => 'select', 'options' => ['name' => 'Название товара', 'name_sku' => 'Название товара + артикул', 'brand_name' => 'Бренд + название товара'], 'hint' => 'Авито принимает до 50 знаков — длинные названия сокращаются по словам. У отдельного товара название можно задать вручную в списке объявлений.', 'attrs' => $dis]) ?>
      <p class="a-muted">Описание Авито создаётся автоматически из названия одной детали, подтверждённых характеристик и комплектации. Свободный текст, списки марок и аналоги не копируются. Артикул, OEM и совместимость передаются в отдельные поля. Исходное описание сайта не меняется. Проверьте результат в «Проверке каталога».</p>
    </section>

    <section class="a-card" id="av-fields">
      <h2>Поля карточки → поля Авито</h2>
      <p class="a-muted">Откуда брать значения для полей Авито. «Автоматически» подходит для большинства товаров.</p>
      <div class="a-grid2">
        <?= a_field('oem_source', 'Номер детали OEM', 'auto', ['type' => 'select', 'options' => $oemOpts, 'hint' => 'Ищем в OEM-поле, характеристиках и подписанных строках карточки. Складской артикул, штрихкод и ID маркетплейса не подставляются. См. «Проверка каталога».', 'attrs' => $dis]) ?>
        <?= a_field('country_attr', 'Страна происхождения', $s['country_attr'], ['type' => 'select', 'options' => $attrOpts, 'hint' => 'Автоматически — из «Страна производства» или «Страна происхождения».', 'attrs' => $dis]) ?>
        <?= a_field('country', 'Страна, если в карточке не указана', $s['country'], ['optional' => true, 'placeholder' => 'Не указывать', 'attrs' => ' list="av-countries"' . $dis]) ?>
        <?= a_field('nds', 'Ставка НДС', $s['nds'], ['type' => 'select', 'options' => ['attr' => 'Из характеристики «Ставка НДС»', '' => 'Не передавать', 'Без НДС' => 'Без НДС', '0' => '0 %', '5' => '5 %', '7' => '7 %', '10' => '10 %', '22' => '22 %'], 'attrs' => $dis]) ?>
      </div>
      <datalist id="av-countries"><?php foreach (avito_ref('countries')['values'] ?? [] as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>
      <table class="a-table a-table-compact av-map"><thead><tr><th>В карточке сайта</th><th>На Авито</th></tr></thead><tbody>
        <tr><td>Название</td><td>Название объявления (Title)</td></tr>
        <tr><td>Описание, артикул</td><td>Описание (Description)</td></tr>
        <tr><td>Бренд</td><td>Производитель (Brand) — по справочнику Авито, см. «Бренды»</td></tr>
        <tr><td>OEM-номер</td><td>Номер детали OEM (OEM)</td></tr>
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
    <?php if ($owner): ?><div class="av-save"><button class="a-btn a-btn-primary" type="submit">Сохранить настройки</button></div><?php endif; ?>
  </form>

  <section class="a-card" id="av-profile">
    <h2>Подключение источника в Авито</h2>
    <p>Один раз подключите ссылку ниже в аккаунте Авито. Без этого отправка не работает. Если подключаете вручную, включите расписание непосредственно в кабинете.</p>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="verify_source"><input type="hidden" name="back" value="/admin/avito/settings#av-profile"><button class="a-btn a-btn-soft" <?= avito_configured()?'':'disabled' ?>>Проверить ссылку и расписание в Авито</button></form>
    <p>Адрес файла с товарами для Авито:</p>
    <p class="av-url"><code><?= h(avito_feed_url()) ?></code> <button type="button" class="a-btn a-btn-ghost a-btn-sm" data-copy="<?= h(avito_feed_url()) ?>" data-copy-msg="Адрес файла скопирован"><?= a_icon('copy') ?><span>Скопировать</span></button> <a class="a-btn a-btn-ghost a-btn-sm" href="/admin/avito/feed" target="_blank" rel="noopener">Открыть файл</a></p>
    <p class="a-hint">Ссылка на XML работает независимо от проверки тарифа и доступа к API. Добавьте нужные товары через раздел «Объявления». Выборочная выгрузка сохраняет ранее добавленные позиции.</p>
    <div class="av-btns"><a class="a-btn a-btn-primary" href="https://www.avito.ru/autoload/settings" target="_blank" rel="noopener">Открыть автозагрузку Авито</a> <a class="a-btn a-btn-ghost" href="/admin/avito/feed?download=1">Скачать XML</a></div>
    <?php if ($prof && avito_profile_manual()): ?><p class="a-muted">Ссылка отмечена как подключённая — <?= h(av_when($prof['at'])) ?>. Расписание меняется в Авито. Статусы поступают только при доступном API v4.</p><?php elseif ($prof): ?><p class="a-muted">Подключён через API <?= h(av_when($prof['at'])) ?> · выгрузка <?= $prof['enabled'] ? 'включена' : 'выключена' ?> · <?= (int)$prof['interval'] === 1 ? 'каждый час' : 'раз в ' . (int)$prof['interval'] . ' ч' ?> · файлов в профиле: <?= (int)$prof['feeds'] ?></p><?php endif; ?>
    <?php if ($owner): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="manual_connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <label class="av-chk"><input type="checkbox" name="confirmed" value="1" required> Я добавил эту ссылку в автозагрузку своего аккаунта Авито и проверил настройки размещения.</label>
      <div class="av-btns"><button class="a-btn a-btn-soft" type="submit">Ссылка добавлена, сохранить</button></div>
    </form><?php endif; ?>
    <?php if ($owner): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <?php if (!$prof || avito_profile_manual()): ?><label class="av-chk"><input type="checkbox" name="agree" value="1"> Принимаю <a href="https://support.avito.ru/articles/203867776" target="_blank" rel="noopener">правила автозагрузки Авито</a> — нужно, когда профиль создаётся впервые</label><?php endif; ?>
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
  if (a_require_post()) {
    if (!is_owner()) { flash('Изменять поля может владелец.','err');redirect('/admin/avito/categories'); }
    $map=[];$fixed=[];$codes=array_column(attributes_all(),'code');
    foreach($fields as $f) { if(!avito_schema_scalar_rule($f))continue;$tag=$f['tag'];$code=(string)($_POST['map'][$tag]??'');if(in_array($code,$codes,true))$map[$tag]=$code; $v=trim((string)($_POST['fixed'][$tag]??''));$opts=array_map('strval',array_column((array)(avito_schema_scalar_rule($f)['values']??[]),'value'));if(!$code && $v!=='' && in_array($v,$opts,true) && avito_category_fixed_allowed($f))$fixed[$tag]=$v; }
    $saved=(array)(setting_raw('avito_cats')?:[]);$r['field_map']=$map;$r['field_fixed']=$fixed;$saved[$id]=$r;setting_save('avito_cats',$saved);avito_touch();flash('Соответствия сохранены.');redirect('/admin/avito/fields/'.$id);
  }
  a_head('Авито · Поля категории','/avito'); ?>
  <div class="a-page-head"><div><h1><?= h($cats[$id]['name']) ?> · поля Авито</h1><p class="a-muted">Раздел: <?= h($r['leaf']) ?></p></div><a class="a-btn a-btn-soft" href="/admin/avito/categories">Назад к категориям</a></div><?= av_tabs('/categories') ?>
  <section class="a-card"><p>Поля получены из API Авито. Автоматически используются совпадающие характеристики товара. Можно выбрать другой источник для незаполненных скалярных полей. Номера и стандартные поля заполняются по правилам интеграции.</p>
  <?php if(!$fields):?><p>Схема ещё не получена. Нажмите «Обновить поля из API» в категориях.</p><?php else: ?>
  <form method="post"><?= csrf_field() ?><table class="a-table a-table-compact"><thead><tr><th>Поле Авито</th><th>Источник из каталога</th></tr></thead><tbody><?php foreach($fields as $f):$rule=avito_schema_scalar_rule($f);if(!$rule)continue;$tag=$f['tag'];?><tr><td><?= h($f['label']??$tag) ?> <small><?= h($tag) ?><?= !empty($rule['required'])?' · обязательно':'' ?></small></td><td><select name="map[<?= h($tag) ?>]"<?= is_owner()?'':' disabled' ?>><?php foreach(av_attr_options('Автоматически') as $code=>$name):?><option value="<?= h($code) ?>"<?= ($r['field_map'][$tag]??'')===$code?' selected':'' ?>><?= h($name) ?></option><?php endforeach;?></select><?php if(avito_category_fixed_allowed($f)&&!empty($rule['values'])):?><select name="fixed[<?= h($tag) ?>]"<?= is_owner()?'':' disabled' ?>><option value="">Без общего значения</option><?php foreach($rule['values'] as $v):$val=(string)($v['value']??'');if($val==='')continue;?><option value="<?= h($val) ?>"<?= ($r['field_fixed'][$tag]??'')===$val?' selected':'' ?>><?= h($val) ?></option><?php endforeach;?></select><?php endif;?></td></tr><?php endforeach;?></tbody></table><?php if(is_owner()):?><button class="a-btn a-btn-primary">Сохранить</button><?php endif;?></form><?php endif;?></section><?php a_foot();return;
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
  $stLabel = ['processing' => ['На обработке', 'warn'], 'success' => ['Без ошибок', 'ok'], 'success_warning' => ['Есть ошибки в объявлениях', 'warn'], 'error' => ['Ошибка', 'err']];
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
      <?php foreach ($up['list'] as $u): [$lbl, $pill] = $stLabel[$u['status']] ?? [$u['status'] ?: '—', 'gray']; ?>
      <li><div><b><?= h($u['at'] ? ru_date(date('Y-m-d H:i:s', strtotime($u['at']))) : '—') ?></b><span class="a-pill a-pill-<?= h($pill) ?>"><?= h($lbl) ?></span>
        <small><?= h(['Url' => 'по расписанию', 'OpenAPI' => 'запуск из панели', 'Web' => 'вручную в кабинете', 'Email' => 'по почте'][$u['source']] ?? $u['source']) ?> · объявлений: <?= (int)$u['count'] ?></small></div>
        <?php if ($u['sections']): ?><p class="av-secs"><?php foreach ($u['sections'] as $sec): ?><span><?= h($sec['title']) ?>: <b><?= (int)$sec['count'] ?></b><?php if ($sec['sub']): ?> (<?= h(implode(', ', array_map(fn($x) => $x['title'] . ' — ' . $x['count'], $sec['sub']))) ?>)<?php endif; ?></span><?php endforeach; ?></p><?php endif; ?>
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

/* ================= объявления ================= */
a_head('Авито', '/avito');
$listCsrf=csrf_field();
$restoreKey='av_restore_'.shop_id('avito');
$restoreSelection=$_SESSION[$restoreKey] ?? '';
if (empty($_SERVER['HTTP_X_AVITO_FILTER'])) unset($_SESSION[$restoreKey]);
if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
if (empty($_SERVER['HTTP_X_AVITO_FILTER'])) {
  header('X-Accel-Buffering: no');
  echo '<script src="'.asset('js/avito-progress.js').'" data-initial></script>';
  if (ob_get_level()) ob_flush();
  flush();
}
$cat = admin_avito_list();
($GLOBALS['avito_progress'])('Загружено карточек', count($cat), count($cat));
$cats = categories_all(false);
$f = [
  'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
  'st' => (string)($_GET['st'] ?? ''),
  'cat' => (int)($_GET['cat'] ?? 0),
  'sort' => (string)($_GET['sort'] ?? ''),
];
$counts = ['ready' => 0, 'feed' => 0, 'active' => 0, 'review' => 0, 'wait' => 0, 'rejected' => 0, 'hidden' => 0, 'off' => 0, 'problem' => 0, 'schema' => 0, 'fitment'=>0, 'codeconflict'=>0];
$rows = [];
$qn = norm_code($f['q']); $ql = mb_strtolower($f['q']);
foreach ($cat as $id => $row) {
  $st = $row['st'];
  if (!empty($row['item']['in_feed'])) $counts['feed']++;
  if (isset($counts[$st['k']]) && !in_array($st['k'],['problem','ready','schema'],true)) $counts[$st['k']]++;
  $row['ready_all'] = in_array($row['reason'], ['', 'Не выбрано для выгрузки'], true); // попадёт в файл в режиме «Весь каталог»
  $row['broken'] = $row['ready_all'] && $row['problems'];
  $issues=$row['broken'] && empty($row['schema_missing']) ? implode(' ', $row['problems']) : '';
  $fitment=str_contains($issues,'Авто для') || str_contains($issues,'CompatibleCars');
  $codeConflict=str_contains($issues,'Разные значения «');
  if ($fitment) $counts['fitment']++;
  if ($codeConflict) $counts['codeconflict']++;
  if ($row['broken']) $counts[!empty($row['schema_missing']) ? 'schema' : 'problem']++;
  if ($row['ready_all'] && !$row['problems']) $counts['ready']++;
  if ($ql !== '') {
    $codes = norm_code($row['p']['sku'] . ' ' . $row['p']['oem'] . ' ' . implode(' ', $row['oem_info']['candidates'] ?? []));
    if (!str_contains(mb_strtolower($row['p']['name']), $ql) && ($qn === '' || !str_contains($codes, $qn))) continue;
  }
  if ($f['cat'] && (int)$row['p']['category_id'] !== $f['cat']) continue;
  $ok = match ($f['st']) {
    '' => (int)$row['p']['published'] || (int)$row['item']['avito_id'],
    'feed' => !empty($row['item']['in_feed']), 'test' => (int)$row['item']['test'], 'excluded' => (int)$row['item']['excluded'],
    'nowb' => $row['price']['wb'] === null && (int)$row['p']['published'],
    'own' => $row['item']['discount'] !== null || $row['item']['price_fixed'] !== null,
    'fitment' => $fitment, 'codeconflict' => $codeConflict,
    'problem' => $row['broken'] && empty($row['schema_missing']),
    'schema' => $row['broken'] && !empty($row['schema_missing']),
    'ready' => $row['ready_all'] && !$row['problems'],
    'review' => in_array($st['k'], ['review', 'wait'], true),
    default => $st['k'] === $f['st'],
  };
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
$page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
$pageRows = array_slice($rows, ($page - 1) * $per, $per, true);
$query = array_filter($f);
$href = fn(array $o = []) => '/admin/avito' . (($qq = http_build_query(array_filter($o + $query))) ? '?' . $qq : '');
$selfHref = $href(['page' => $page > 1 ? $page : null]);
$sync = setting_raw('avito_sync');
$feedMeta = setting_raw('avito_feed');
$wait = avito_upload_wait();
$testN = (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1');
$pubN = count(array_filter($cat, fn($r) => (int)$r['p']['published']));
$steps = av_steps($s);
$stepsDone = count(array_filter($steps, fn($x) => $x[1]));
$check = avito_check_snapshot();
$waitTitle = $wait ? 'Авито разрешает загрузку раз в час. Можно через ' . ceil($wait / 60) . ' мин.' : '';
?>
<div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Публикация товаров и статусы объявлений</p></div><div class="a-head-btns">
<form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="sync"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-soft" type="submit"<?= avito_configured()?'':' disabled' ?>>Обновить статусы</button></form></div></div>
<?= av_tabs('') ?>
<?php $profile=setting_raw('avito_profile');$source=setting_raw('avito_source_check');$read=setting_raw('avito_feed_read');$send=setting_raw('avito_send_result');$feedError=setting_raw('avito_feed_error'); ?>
<section class="a-card av-overview"><div class="av-overview-head"><div><h2>Публикация на Авито</h2>
<p><b><?= $s['mode']==='all'&&$s['enabled']?'Автопубликация включена на сайте':'Автопубликация всего каталога выключена' ?></b> — <?= $s['mode']==='all'?'новые готовые товары входят в файл автоматически':'новые товары нужно выбрать вручную' ?>. <?= $source && $source['state']==='verified' && !empty($source['enabled']) ? 'Расписание подтверждено Авито на '.h(av_when($source['at']??null)).'.' : 'Расписание на стороне Авито пока не подтверждено.' ?></p>
</div></div><div class="av-diagnostics"><p><b>Подключение:</b> <?= !$profile?'Источник не подтверждён':(avito_profile_manual()?'Ссылка отмечена как подключённая':'Источник настроен через API') ?>. <a href="/admin/avito/settings#av-profile">Настройки подключения</a></p>
<?php if($source):?><p class="a-muted">Проверка источника <?= h(av_when($source['at']??null)) ?>: <?= h($source['message']) ?></p><?php endif; ?>
<p><b>Последний сформированный файл:</b> <?= $feedMeta ? (int)$feedMeta['count'].' товаров · '.h(av_when($feedMeta['at'])):'ещё не создан' ?>. <b>Последнее чтение публичной ссылки:</b> <?= $read?h(av_when($read['at'])).(!empty($read['stale'])?' (старый файл)':''):'не зафиксировано' ?>. <small>Чтение ссылки не означает публикацию.</small></p>
</div><?php if(!empty($feedMeta['retained'])): ?><p class="a-flash a-flash-warn">У <?= (int)$feedMeta['retained'] ?> ранее отправленных товаров оставлена прежняя запись XML: не хватает обязательных данных. Остальные объявления обновлены. <a href="/admin/avito/audit">Проверить карточки</a></p><?php endif; ?><?php if($feedError):?><p class="a-flash a-flash-err"><?= h($feedError['message']) ?> <a href="/admin/avito/audit">Проверить карточки</a></p><?php endif; ?>
<?php if($send):?><p class="a-flash a-flash-<?= $send['state']==='accepted'?'ok':'warn' ?>"><b>Последняя отправка:</b> <?= h(av_when($send['at'])) ?> · <?= h($send['message']) ?></p><?php endif; ?>
<div class="av-btns">
<?php if(is_owner()&&($s['mode']!=='all'||!$s['enabled']||!$source||$source['state']!=='verified'||empty($source['enabled']))):?><form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="auto_enable"><button class="a-btn a-btn-primary" data-confirm="Включить или подтвердить автоматическую публикацию всех готовых товаров, включая будущие? Это может изменить расписание всего профиля Авито. Размещение может быть платным."><?= $s['mode']==='all'&&$s['enabled'] ? 'Подтвердить расписание Авито' : 'Включить автопубликацию' ?></button></form><?php else:?><a class="a-btn a-btn-soft" href="/admin/avito/settings#av-upload">Настроить автопубликацию</a><?php endif;?>
<?php if($send&&in_array($send['state'],['failed','waiting'],true)&&avito_configured()&&!$wait):?><form method="post" action="/admin/avito/act"><?= $listCsrf ?><input type="hidden" name="act" value="upload"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-soft" data-confirm="Повторить обработку всего файла и других источников профиля? Авито может списать плату за размещение.">Повторить после ошибки</button></form><?php endif;?>
</div><p class="a-muted">Для опубликованных товаров выберите «Обновить на Авито». Сайт сохранит ID объявлений. Статус публикации появится после обработки на площадке.</p></section>
<?php if(!empty($sync['live_error'])):?><div class="a-flash a-flash-warn">Текущие статусы Core API недоступны: <?= h($sync['live_error']) ?>. Данные отчётов могут отставать от кабинета.</div><?php endif;?>

<?php if ($check && empty($check['token']) && $check['error']): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($check['error']) ?> <a href="/admin/avito/settings#av-keys">Проверить снова</a></span></div><?php endif; ?>

<nav class="a-product-statuses av-statuses" aria-label="Быстрые фильтры" data-avito-statuses>
  <?php foreach ([
    ['ready', 'Готовы', $counts['ready'], 'sky'],
    ['feed', 'В XML', $counts['feed'], 'violet'],
    ['active', 'Опубликовано', $counts['active'], 'mint'],
    ['review', 'В обработке', $counts['review'] + $counts['wait'], 'sky'],
    ['rejected', 'Отклонено', $counts['rejected'], 'danger'],
    ['hidden', 'Скрыто', $counts['hidden'], 'sky'],
    ['problem', 'Нужны данные', $counts['problem'], 'violet'],
    ['schema', 'Ожидают схему', $counts['schema'], 'sky'],
  ] as [$k, $label, $n, $tone]): ?>
  <a class="a-btn a-btn-tone a-tone-<?= $tone ?>" data-avito-status="<?= h($k) ?>"
     href="<?= h($href(['st' => $f['st'] === $k ? null : $k, 'page' => null])) ?>"<?= $f['st'] === $k ? ' aria-current="true"' : '' ?>>
    <?= h($label) ?> <b><?= $n ?></b>
  </a>
  <?php endforeach; ?>
</nav>

<form class="a-filters a-product-filters av-filters" method="get" action="/admin/avito" data-avito-filters>
  <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Артикул, OEM или название" aria-label="Поиск"></label>
  <select name="st" aria-label="Статус"><?php foreach (['' => 'Все товары сайта', 'ready' => 'Готовы к отправке', 'feed' => 'В последнем файле', 'active' => 'Опубликовано', 'review' => 'На проверке', 'rejected' => 'Отклонено', 'hidden' => 'Скрыто', 'off' => 'Снято', 'problem' => 'Нужны данные', 'fitment'=>'Нет совместимости ('.$counts['fitment'].')', 'codeconflict'=>'Коды расходятся ('.$counts['codeconflict'].')', 'schema' => 'Ожидают схему', 'out' => 'Не выгружаются', 'excluded' => 'Отмечены «Не выгружать»', 'nowb' => 'Без цены WB', 'own' => 'Своя скидка или цена'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['st'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <select name="cat" aria-label="Категория"><option value="">Все категории</option><?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $f['cat'] === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
  <select name="sort" aria-label="Порядок"><?php foreach (['' => 'Как в каталоге', 'name' => 'По названию', 'price_desc' => 'Сначала дорогие', 'price_asc' => 'Сначала дешёвые', 'updated' => 'Недавно обновлённые'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <button class="a-btn a-btn-soft" type="submit">Найти</button>
  <a class="a-btn a-btn-ghost" href="/admin/avito" data-avito-filter-link>Сбросить</a>
</form>
<p class="av-filter-feedback a-muted" role="status" data-avito-filter-feedback></p>
<form id="av-bulk" class="a-card av-bulk" method="post" action="/admin/avito/act" data-avito-bulk>
  <?= $listCsrf ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
  <input type="hidden" name="scope" value="selected">
  <input type="hidden" name="selection" value="<?= h($restoreSelection) ?>">
  <input type="hidden" name="doc_snapshot" disabled>
  <script type="application/json" data-avito-index><?= json_encode(array_map(static fn($r) => [
    $r['p']['sku'], $r['doc_state'], !$r['problems'] && $r['base_reason']==='', $r['st']['k']==='active'
  ], $rows), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  <div class="av-bulk-sel">
    <label class="av-chk"><input type="checkbox" data-avito-all> На странице <span data-page-size><?= count($pageRows) ?></span></label>
    <label class="av-chk"><input type="checkbox" data-select-filter> Выбрать все по фильтру <span data-avito-filter-count><?= $total ?></span></label>
    <button class="a-btn a-btn-ghost a-btn-sm" type="button" data-clear-selection>Снять выбор</button>
  </div>
  <div class="av-selection" aria-live="polite"><strong>Выбрано <output data-avito-count>0</output></strong><span data-avito-scope-hint>Отметьте товары для отправки или изменения.</span></div>
  <div class="av-bulk-actions">
    <button class="a-btn a-btn-soft" type="button" data-avito-bulk-open hidden>Действия</button>
    <button class="a-btn a-btn-primary" type="submit" name="publish_selected" value="1" formnovalidate>Отправить на Авито</button>
  </div>
  <dialog class="av-dialog" data-avito-bulk-dialog aria-labelledby="av-bulk-title">
    <header class="av-dialog-head">
      <h2 id="av-bulk-title">Действия · выбрано <span data-dialog-count></span></h2>
      <button type="button" class="a-btn a-btn-soft a-btn-sm" data-avito-bulk-close autofocus>Закрыть</button>
    </header>
    <div class="av-bulk-options">
    <section class="av-bulk-panel"><h3>Цена и скидка</h3><div class="av-bulk-price"><div class="av-bulk-disc"><label for="av-bulk-discount" class="a-lbl">Скидка, %</label><div class="discount-step"><input id="av-bulk-discount" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div><button class="a-btn a-btn-tone a-tone-mint" type="submit" name="op" value="discount">Задать скидку</button></div>
    <div class="av-bulk-reset"><button class="a-btn a-btn-soft" type="submit" name="op" value="discount_reset" formnovalidate>Сбросить скидку</button><button class="a-btn a-btn-soft" type="submit" name="op" value="price_reset" formnovalidate>Сбросить свою цену и название</button></div></section>
    <section class="av-bulk-panel"><h3>Снятие с публикации</h3><p>Исключить товары из следующих загрузок. Авито может снять объявления.</p><button class="a-btn a-btn-tone a-tone-danger" type="submit" name="op" value="exclude" formnovalidate>Исключить из выгрузки</button><button class="a-btn a-btn-soft" type="submit" name="op" value="include" formnovalidate>Вернуть в выгрузку</button></section>
    <?php if (is_owner()): ?>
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
  <details class="av-catalog-send"><summary>Отправка всего каталога</summary>
    <p>Фильтры и отметки не учитываются. В файл войдут все готовые товары, кроме исключённых.</p>
    <button class="a-btn a-btn-soft" name="publish_catalog" value="1" formnovalidate>Отправить весь каталог</button>
  </details>
</form>

<div data-avito-results data-rounding="<?= (int)$s['rounding'] ?>">
<p class="a-muted av-count"><?= av_n($total, 'товар', 'товара', 'товаров') ?><?= $pages > 1 ? ' · страница ' . $page . ' из ' . $pages : '' ?><?php if ($feedMeta): ?> · файл для Авито собран <?= h(av_when($feedMeta['at'])) ?> · <a href="/admin/avito/feed" target="_blank" rel="noopener">открыть файл</a><?php endif; ?></p>
<?php if (!$pageRows): ?>
  <div class="a-card a-empty"><p><?= $query ? 'Ничего не нашли.' : 'Каталог пуст.' ?></p><?php if ($query): ?><a class="a-btn a-btn-soft" href="/admin/avito">Сбросить фильтры</a><?php endif; ?></div>
<?php else: ?>

<ul class="av-list" data-avito-rows>
  <?php foreach ($pageRows as $row) echo av_row($row, $cats, $selfHref); ?>
</ul>
<?php endif; ?>
<?php if ($pages > 1): ?><nav class="av-pages" aria-label="Страницы"><?php if ($page > 1): ?><a data-avito-filter-link href="<?= h($href(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>" aria-label="Предыдущая страница">‹</a><?php endif; ?><?php for ($i = 1; $i <= $pages; $i++): if ($i > 1 && $i < $pages && abs($i - $page) > 2) { if ($i === 2 || $i === $pages - 1) echo '<span>…</span>'; continue; } ?><a data-avito-filter-link href="<?= h($href(['page' => $i > 1 ? $i : null])) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?><?php if ($page < $pages): ?><a data-avito-filter-link href="<?= h($href(['page' => $page + 1])) ?>" aria-label="Следующая страница">›</a><?php endif; ?></nav><?php endif; ?>
</div>
<?php a_foot();
