<?php
/** Раздел «Авито»: объявления (цены, скидки, пробная партия, исключения, статусы), категории, настройки, история. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

$sub = $a[1] ?? '';
$s = avito_settings();
$back = function (string $fallback = '/admin/avito') {
  $to = (string)($_POST['back'] ?? '');
  return strpos($to, '/admin/avito') === 0 && !preg_match('~[\r\n]~', $to) ? $to : $fallback;
};
$ajax = ($_SERVER['HTTP_X_AVITO'] ?? '') === '1';

/* ---------- общие части ---------- */
function av_tabs(string $on): string {
  $tabs = ['' => 'Объявления', '/categories' => 'Категории', '/settings' => 'Настройки', '/history' => 'История загрузок'];
  $o = '<nav class="a-tabs av-tabs" aria-label="Разделы Авито">';
  foreach ($tabs as $p => $t) $o .= '<a href="/admin/avito' . $p . '"' . ($p === $on ? ' aria-current="page"' : '') . '>' . h($t) . '</a>';
  return $o . '</nav>';
}
function av_when(?string $at): string { return $at ? ru_date($at) : '—'; }
function av_pct($v): string { return rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }
function av_rub($n): string { return number_format(round((float)$n), 0, ',', ' ') . ' ₽'; }
function av_n(int $n, string $one, string $few, string $many): string { return $n . ' ' . plural($n, $one, $few, $many); }
/** Список по алфавиту (ё = е, без учёта регистра), ключи сохраняются */
function av_alpha(array $rows, string $key = 'name'): array { return names_alpha($rows, $key); }
/** Шаги запуска: что сделано, что дальше */
function av_steps(array $s): array {
  $check = setting_raw('avito_check');
  $keys = avito_configured();
  $tariff = $keys && $check && !$check['error'] && $check['autoload'];
  $prof = (bool)setting_raw('avito_profile');
  $trial = (int)q_val("SELECT COUNT(*) FROM avito_runs WHERE kind='test' AND result='Запущена'") > 0;
  return [
    ['Ключи API', $keys && (!$check || $check['token']), '/admin/avito/settings#av-keys', 'client_id и client_secret из кабинета Авито'],
    ['Тариф с автозагрузкой', $tariff, '/admin/avito/settings#av-keys', $check && $check['error'] ? 'Авито пока не дал доступ к автозагрузке' : 'проверка подключения'],
    ['Категории', setting_raw('avito_cats') !== null, '/admin/avito/categories', 'разделы Авито для категорий сайта'],
    ['Профиль автозагрузки', $prof, '/admin/avito/settings#av-profile', 'файл сайта подключён к Авито'],
    ['Пробная партия', $trial, '/admin/avito?st=test', 'до ' . AVITO_TEST_LIMIT . ' товаров для проверки'],
    ['Весь каталог', $s['mode'] === 'all' && $s['enabled'] && $prof, '/admin/avito/settings#av-upload', 'автоматическая выгрузка по расписанию'],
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
  $title = avito_title($p, $it);
  $base = $pr['base'];
  ob_start(); ?>
  <li class="av-row" id="av-<?= $id ?>" data-id="<?= $id ?>" data-base="<?= $base !== null ? h(round($base, 2)) : '' ?>">
    <label class="av-sel"><input type="checkbox" form="av-bulk" name="ids[]" value="<?= $id ?>"><span class="a-sr-m">Выбрать <?= h($p['sku']) ?></span></label>
    <a class="av-img" href="/admin/avito/preview/<?= $id ?>" title="Как увидит Авито"><?php if ($ph && ($src = img_url($ph, 400))): ?><img src="<?= h($src) ?>" alt="" loading="lazy" width="64" height="64"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
    <div class="av-main">
      <a class="av-name" href="/admin/avito/preview/<?= $id ?>" title="<?= h($p['name']) ?>"><?= h($title) ?></a>
      <p class="av-meta"><span class="av-sku"><?= h($p['sku']) ?></span><span><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></span></p>
      <p class="av-tags" data-avito-tags><?php if ((int)$it['test']): ?><span class="av-tag">Пробная партия</span><?php endif; ?><?php if ((int)$it['excluded']): ?><span class="av-tag av-tag-off">Не выгружать</span><?php endif; ?><?php if ($it['discount'] !== null): ?><span class="av-tag av-tag-own">Своя скидка</span><?php endif; ?><?php if ($it['price_fixed']): ?><span class="av-tag av-tag-own">Своя цена</span><?php endif; ?></p>
    </div>
    <div class="av-st" data-avito-st>
      <p class="av-st-top"><span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span><?php if ($it['avito_url']): ?> <a href="<?= h($it['avito_url']) ?>" target="_blank" rel="noopener">На Авито <?= a_icon('external') ?></a><?php endif; ?></p>
      <?php if ($it['feed_at']): ?><small>Обновлено <?= h(av_when($it['feed_at'])) ?></small><?php endif; ?>
      <?php if ($st['why']): ?><p class="av-why<?= in_array($st['k'], ['rejected', 'problem'], true) ? ' is-err' : '' ?>"><?= h($st['why']) ?></p><?php endif; ?>
      <?php if ($st['k'] === 'out' && $row['problems'] && $row['reason'] === 'Не в пробной партии'): ?><p class="av-why is-err">Не готово: <?= h(implode('; ', $row['problems'])) ?></p><?php endif; ?>
      <?php foreach ($row['warnings'] as $w): ?><p class="av-why"><?= h($w) ?></p><?php endforeach; ?>
    </div>
    <form class="av-edit" method="post" action="/admin/avito/act" data-avito-row>
      <?= csrf_field() ?><input type="hidden" name="act" value="row"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="flags" value="1"><input type="hidden" name="back" value="<?= h($back . '#av-' . $id) ?>">
      <div class="av-prices">
        <div class="av-pc"><span>Цена WB</span><b><?= $pr['wb'] !== null ? h(av_rub($pr['wb'])) : '<span class="a-muted">нет</span>' ?></b></div>
        <div class="av-pc av-pc-disc"><label for="avd-<?= $id ?>">Скидка, %</label>
          <div class="discount-step"><input id="avd-<?= $id ?>" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $it['discount'] !== null ? h(av_pct($it['discount'])) : '' ?>" placeholder="<?= h(av_pct($pr['fixed'] ? 0 : $pr['discount'])) ?>" title="Пусто — скидка <?= h($pr['discount_from'] === 'категории' ? 'категории' : 'общая') ?>" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div>
        <div class="av-pc av-pc-total"><span>На Авито</span><output data-avito-total><?= $pr['price'] !== null ? h(av_rub($pr['price'])) : '—' ?></output></div>
      </div>
      <div class="av-flags">
        <label class="a-switch a-switch-sm"><input type="checkbox" name="test" value="1"<?= (int)$it['test'] ? ' checked' : '' ?> data-avito-flag><span class="a-sw" aria-hidden="true"></span><span>Пробная партия</span></label>
        <label class="a-switch a-switch-sm"><input type="checkbox" name="include" value="1"<?= (int)$it['excluded'] ? '' : ' checked' ?> data-avito-flag><span class="a-sw" aria-hidden="true"></span><span>Выгружать</span></label>
      </div>
      <details class="av-more"<?= $it['price_fixed'] || $it['title'] ? ' open' : '' ?>><summary>Своя цена и название</summary>
        <div class="av-more-grid">
          <label>Своя цена, ₽<input name="price_fixed" inputmode="numeric" value="<?= $it['price_fixed'] ? (int)$it['price_fixed'] : '' ?>" placeholder="От цены WB"></label>
          <label>Название на Авито <small>до 50 знаков</small><input name="title" maxlength="50" value="<?= h((string)$it['title']) ?>" placeholder="<?= h(avito_title($p, ['title' => null] + $it)) ?>"></label>
        </div>
      </details>
      <div class="av-save-row"><button class="a-btn a-btn-tone a-tone-mint a-btn-sm" type="submit" data-avito-save>Сохранить</button><small class="av-row-msg" role="status" data-avito-msg></small></div>
    </form>
  </li>
  <?php return (string)ob_get_clean();
}

/* ================= действия ================= */
if ($sub === 'act') {
  if (!a_require_post()) redirect('/admin/avito');
  $act = (string)($_POST['act'] ?? '');
  $msg = ''; $kind = 'ok';
  try {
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
        if (!empty($_POST['flags'])) {
          $test = !empty($_POST['test']) ? 1 : 0;
          $excluded = !empty($_POST['include']) ? 0 : 1;
          if ($test && !(int)$cur['test'] && (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1') >= AVITO_TEST_LIMIT)
            throw new DomainException('В пробной партии уже ' . AVITO_TEST_LIMIT . ' товаров — это предел. Уберите лишние, чтобы добавить этот.');
        }
        q('UPDATE avito_items SET discount=?, price_fixed=?, title=?, test=?, excluded=? WHERE product_id=?', [$disc, $fixed === '' ? null : (int)$fixed, $title === '' ? null : $title, $test, $excluded, $id]);
        $msg = $test !== (int)$cur['test'] ? ($test ? 'Добавлен в пробную партию.' : 'Убран из пробной партии.')
          : ($excluded !== (int)$cur['excluded'] ? ($excluded ? 'Не будет выгружаться на Авито.' : 'Снова выгружается на Авито.') : 'Сохранено.');
        avito_touch();
        if ($ajax) {
          $cat = avito_catalog([$id]);
          json_out(['ok' => true, 'msg' => $msg, 'html' => av_row($cat[$id], categories_all(false), (string)preg_replace('~#.*$~', '', $back()))]);
        }
        break;
      }
      case 'bulk': {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (($_POST['scope'] ?? '') === 'filter') $ids = array_map('intval', explode(',', (string)($_POST['filter_ids'] ?? '')));
        $ids = array_values(array_filter($ids));
        if (!$ids) throw new DomainException('Отметьте товары галочками или выберите «Все по фильтру».');
        avito_items($ids);
        $in = implode(',', $ids); $n = count($ids);
        $op = (string)($_POST['op'] ?? '');
        switch ($op) {
          case 'test_add':
            $free = AVITO_TEST_LIMIT - (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1');
            $add = $free > 0 ? array_column(q_all("SELECT product_id FROM avito_items WHERE test=0 AND product_id IN ($in) LIMIT " . $free), 'product_id') : [];
            if (!$add) throw new DomainException('В пробной партии уже ' . AVITO_TEST_LIMIT . ' товаров. Уберите лишние, чтобы добавить новые.');
            q('UPDATE avito_items SET test=1 WHERE product_id IN (' . implode(',', array_map('intval', $add)) . ')');
            $msg = 'В пробную партию добавлено: ' . count($add) . '.' . (count($add) < $n ? ' Остальные не поместились — предел ' . AVITO_TEST_LIMIT . '.' : '');
            break;
          case 'test_remove': q("UPDATE avito_items SET test=0 WHERE product_id IN ($in)"); $msg = 'Убраны из пробной партии: ' . $n . '.'; break;
          case 'exclude': q("UPDATE avito_items SET excluded=1 WHERE product_id IN ($in)"); $msg = 'Не выгружаются на Авито: ' . $n . '.'; break;
          case 'include': q("UPDATE avito_items SET excluded=0 WHERE product_id IN ($in)"); $msg = 'Снова выгружаются: ' . $n . '.'; break;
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
      case 'upload':
      case 'test_upload':
        if (!avito_configured()) throw new DomainException('Сначала укажите ключи в «Настройках».');
        if ($act === 'test_upload') {
          $n = (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1');
          if (!$n) throw new DomainException('Добавьте в пробную партию от 1 до ' . AVITO_TEST_LIMIT . ' товаров.');
          if ($s['mode'] !== 'test') avito_settings_save(['mode' => 'test']);
        }
        avito_catalog_reset();
        $f = avito_upload($act === 'test_upload' ? 'test' : 'manual');
        $msg = 'Загрузка запущена: в файле ' . av_n($f['count'], 'объявление', 'объявления', 'объявлений') . '. Авито обработает его за 10–30 минут — затем нажмите «Обновить статусы».';
        break;
      case 'sync':
        $r = avito_sync_statuses();
        if ($r['error']) { $msg = $r['error']; $kind = 'err'; }
        else $msg = 'Статусы обновлены: ' . av_n($r['items'], 'объявление', 'объявления', 'объявлений') . '.';
        break;
      case 'rebuild':
        $f = avito_feed_build();
        $msg = 'Файл пересобран: ' . av_n($f['count'], 'объявление', 'объявления', 'объявлений') . '.';
        break;
      case 'check':
        $r = avito_check();
        if ($r['error']) { $msg = $r['error']; $kind = 'err'; } else $msg = 'Подключение работает: ключи подходят, автозагрузка доступна.';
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

/* ================= предпросмотр объявления ================= */
if ($sub === 'preview') {
  $id = (int)($a[2] ?? 0);
  $cat = avito_catalog([$id]);
  if (!isset($cat[$id])) { http_response_code(404); a_head('Не найдено', '/avito'); echo '<div class="a-card"><h1>Товар не найден</h1><p><a href="/admin/avito">К объявлениям Авито</a></p></div>'; a_foot(); return; }
  $row = $cat[$id]; $ad = $row['ad']; $st = avito_status($row); $p = $row['p'];
  $labels = ['Id' => 'Номер объявления', 'Title' => 'Название', 'Price' => 'Цена', 'Address' => 'Адрес', 'Category' => 'Категория', 'GoodsType' => 'Вид товара', 'ProductType' => 'Тип товара',
    'SparePartType' => 'Раздел', 'EngineSparePartType' => 'Тип детали двигателя', 'BodySparePartType' => 'Тип детали кузова', 'TransmissionSparePartType' => 'Тип детали трансмиссии',
    'Condition' => 'Состояние', 'AdType' => 'Вид объявления', 'Brand' => 'Производитель', 'OEM' => 'Номер детали OEM', 'Availability' => 'Доступность', 'CountryExpedition' => 'Страна происхождения',
    'NDS' => 'НДС', 'ContactPhone' => 'Телефон', 'ManagerName' => 'Контактное лицо', 'ContactMethod' => 'Способ связи', 'ListingFee' => 'Оплата размещения',
    'WeightForDelivery' => 'Вес для доставки, кг', 'LengthForDelivery' => 'Длина, см', 'WidthForDelivery' => 'Ширина, см', 'HeightForDelivery' => 'Высота, см'];
  a_head('Авито · ' . $p['sku'], '/avito');
  ?>
  <div class="a-page-head"><div><p class="av-crumbs"><a href="/admin/avito">Авито</a> · предпросмотр объявления</p><h1><?= h($ad['Title'] ?? $p['name']) ?></h1>
    <p class="a-muted"><?= h($p['sku']) ?> · <span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span></p></div>
    <div class="a-head-btns"><a class="a-btn a-btn-soft" href="/admin/products/<?= $id ?>">Карточка товара</a><a class="a-btn a-btn-primary" href="/admin/avito?q=<?= h(rawurlencode($p['sku'])) ?>#av-<?= $id ?>">Цена и выгрузка</a></div></div>
  <?php if ($row['problems']): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><b>Не уйдёт на Авито:</b> <?= h(implode('; ', $row['problems'])) ?></span></div><?php endif; ?>
  <?php if ($row['reason']): ?><div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span><?= h($row['reason']) ?></span></div><?php endif; ?>
  <div class="av-pv">
    <section class="a-card av-pv-photos"><h2>Фото <small class="a-muted"><?= count($ad['Images'] ?? []) ?> из <?= AVITO_PHOTOS_MAX ?></small></h2>
      <?php if (!empty($ad['Images'])): ?><ul><?php foreach (array_slice($p['photos'], 0, AVITO_PHOTOS_MAX) as $i => $ph): ?><li><img src="<?= h(img_url($ph, 400)) ?>" alt="Фото <?= $i + 1 ?>"></li><?php endforeach; ?></ul>
      <p class="a-hint">Авито получает фото по ссылкам с сайта в формате JPEG.</p><?php else: ?><p class="a-err">Нет фото — Авито не примет объявление.</p><?php endif; ?>
    </section>
    <section class="a-card"><h2>Поля объявления</h2>
      <table class="a-table a-table-compact av-pv-fields"><tbody>
        <?php foreach ($ad as $k => $v): if (in_array($k, ['Images', 'Description', 'CompatibleCars', 'Delivery'], true)) continue; ?>
          <tr><th><?= h($labels[$k] ?? $k) ?></th><td><?= h($k === 'Price' ? av_rub($v) : (string)$v) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!empty($ad['Delivery'])): ?><tr><th>Доставка</th><td><?= h(implode(', ', $ad['Delivery'])) ?></td></tr><?php endif; ?>
      </tbody></table>
      <?php if (!empty($ad['CompatibleCars'])): ?><h3>Совместимые автомобили</h3><ul class="av-pv-cars"><?php foreach ($ad['CompatibleCars'] as $c): ?><li><?= h($c['Make'] . ' ' . $c['Model'] . ' ' . $c['Generation']) ?></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
    <section class="a-card av-pv-desc"><h2>Описание <small class="a-muted"><?= mb_strlen((string)($ad['Description'] ?? '')) ?> из <?= AVITO_DESC_MAX ?> знаков</small></h2><div class="av-pv-text"><?= nl2br(h((string)($ad['Description'] ?? ''))) ?></div></section>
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
    $patch['client_id'] = $cid;
    $sec = trim(post_plain('client_secret'));
    if ($sec !== '') { if (!preg_match('~^[A-Za-z0-9_-]{10,200}$~', $sec)) $err[] = 'client_secret — латинские буквы и цифры, как в кабинете Авито.'; else $patch['secret'] = avito_secret_enc($sec); }
    $patch['enabled'] = !empty($in['enabled']);
    $patch['mode'] = ($in['mode'] ?? '') === 'all' ? 'all' : 'test';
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
    $oem = (string)($in['oem_source'] ?? 'auto');
    $patch['oem_source'] = in_array($oem, ['auto', 'oem', 'sku', 'none'], true) || (str_starts_with($oem, 'attr:') && in_array(substr($oem, 5), $attrCodes, true)) ? $oem : 'auto';
    foreach (['country_attr', 'dim_weight', 'dim_length', 'dim_width', 'dim_height'] as $k) { $v = (string)($in[$k] ?? ''); $patch[$k] = $v === '' || in_array($v, $attrCodes, true) ? $v : ''; }
    $patch['delivery'] = array_values(array_intersect((array)($in['delivery'] ?? []), avito_delivery_options()));
    $c = trim((string)($in['country'] ?? ''));
    $patch['country'] = $c === '' ? '' : avito_country($c);
    if ($c !== '' && $patch['country'] === '') $err[] = 'Страны «' . $c . '» нет в справочнике Авито — выберите из подсказок.';
    try { $patch['discount'] = avito_discount_value($in['discount'] ?? '0') ?? 0; } catch (DomainException $e) { $err[] = $e->getMessage(); }
    $mp = trim(num_clean((string)($in['min_price'] ?? '')));
    if ($mp !== '' && (!ctype_digit($mp) || (int)$mp > 10000000)) $err[] = 'Минимальная цена — целое число рублей.';
    $patch['min_price'] = (int)$mp;
    foreach (['desc_intro' => 1000, 'desc_footer' => 2000] as $k => $max) {
      $v = trim(str_replace("\r", '', (string)($in[$k] ?? '')));
      if (mb_strlen($v) > $max) $err[] = ($k === 'desc_intro' ? 'Текст в начале' : 'Текст в конце') . ' описания — до ' . $max . ' знаков.';
      if (preg_match('~https?://|www\.~iu', $v)) $err[] = 'Ссылки в описании Авито запрещены — уберите их из текста.';
      $patch[$k] = $v;
    }
    foreach (['compat_all', 'site_link', 'desc_sku', 'desc_brand', 'desc_oem', 'desc_cars', 'cars', 'dims', 'only_in_stock'] as $k) $patch[$k] = !empty($in[$k]);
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
      avito_log('Настройки сохранены' . ($was['mode'] !== $patch['mode'] ? ': режим — ' . ($patch['mode'] === 'all' ? 'весь каталог' : 'пробная партия') : '') . ($was['enabled'] !== $patch['enabled'] ? ', выгрузка ' . ($patch['enabled'] ? 'включена' : 'выключена') : '') . '.');
      $note = ''; $warn = false;
      $keysChanged = isset($patch['secret']) || $cid !== $was['client_id'];
      if ($keysChanged) {
        delete_avito_token();
        if (avito_configured()) { $r = avito_check(); $note .= $r['error'] ? ' Проверка: ' . $r['error'] : ' Ключи проверены — подключение работает.'; $warn = (bool)$r['error']; }
      }
      if (avito_configured() && setting_raw('avito_profile') && ($was['enabled'] !== $patch['enabled'] || (int)$was['interval'] !== $patch['interval'] || $was['mode'] !== $patch['mode'] || $was['report_email'] !== $patch['report_email'])) {
        try { avito_catalog_reset(); avito_profile_connect(false); $note .= ' Профиль Авито обновлён.'; } catch (Throwable $e) { $note .= ' Профиль Авито не обновился: ' . avito_human_error($e); $warn = true; }
      }
      flash(h('Настройки сохранены.' . $note), $warn ? 'warn' : 'ok');
      redirect('/admin/avito/settings');
    }
    $s = array_replace($s, $patch);
  }
  $check = setting_raw('avito_check');
  $prof = setting_raw('avito_profile');
  $brandsUsed = q_all('SELECT b.name, COUNT(*) n FROM products p JOIN brands b ON b.id=p.brand_id WHERE p.published=1 GROUP BY b.id ORDER BY b.name COLLATE NOCASE');
  $noMatch = array_filter($brandsUsed, fn($b) => !avito_brand($b['name']));
  $owner = is_owner();
  $dis = $owner ? '' : ' disabled';
  $attrOpts = av_attr_options('Автоматически');
  $dimOpts = av_attr_options('Не передавать');
  $oemOpts = ['auto' => 'Автоматически (OEM-номер или артикул)', 'oem' => 'Только OEM-номер', 'sku' => 'Артикул товара', 'none' => 'Не передавать'];
  foreach ($attrOpts as $code => $name) if ($code !== '') $oemOpts['attr:' . $code] = 'Характеристика «' . $name . '»';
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
      <?php if ($check): ?>
        <div class="av-check <?= $check['error'] ? 'is-err' : 'is-ok' ?>" role="status">
          <?= a_icon($check['error'] ? 'alert' : 'check-circle') ?>
          <div><b><?= $check['error'] ? 'Есть проблема' : 'Подключение работает' ?></b>
            <?php if ($check['account']): ?><p>Аккаунт Авито: <?= h($check['account']['name'] ?: 'без названия') ?> · № <?= h((string)$check['account']['id']) ?><?php if ($check['account']['profile_url']): ?> · <a href="<?= h($check['account']['profile_url']) ?>" target="_blank" rel="noopener">профиль на Авито</a><?php endif; ?></p><?php endif; ?>
            <?php if ($check['error']): ?><p><?= h($check['error']) ?></p><?php elseif ($check['autoload']): ?><p>Автозагрузка доступна<?= $check['profile'] ? ', профиль автозагрузки найден' : ', профиль создастся при подключении файла' ?>.</p><?php endif; ?>
            <small>Проверено <?= h(av_when($check['checked_at'])) ?></small></div>
        </div>
      <?php endif; ?>
      <p class="a-muted">Ключи выдаёт Авито: кабинет → «Для профессионалов» → «API» (avito.ru/professionals/api). Секрет хранится зашифрованным и в форму не выводится.</p>
      <div class="a-grid2">
        <?= a_field('client_id', 'Идентификатор клиента (client_id)', $s['client_id'], ['attrs' => ' autocomplete="off" spellcheck="false" data-enc' . $dis]) ?>
        <?= a_field('client_secret', 'Секретный ключ (client_secret)', '', ['type' => 'password', 'placeholder' => $s['secret'] ? 'Сохранён — введите новый, чтобы заменить' : 'Вставьте ключ', 'attrs' => ' autocomplete="new-password" spellcheck="false" data-enc' . $dis]) ?>
      </div>
      <?php if (cfg('avito_client_id')): ?><p class="a-hint">Ключи заданы в app/config.php — они важнее значений из этой формы.</p><?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-soft" type="submit" form="av-check"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('check-circle') ?><span>Проверить подключение</span></button></div>
    </section>

    <section class="a-card" id="av-upload">
      <h2>Выгрузка</h2>
      <?= a_check('enabled', 'Автоматическая выгрузка', $s['enabled'], 'Авито сам забирает файл с товарами по расписанию. Выключено — объявления на Авито не меняются.') ?>
      <fieldset class="av-mode"<?= $dis ?>><legend class="a-lbl">Что выгружать</legend>
        <label class="av-mode-opt"><input type="radio" name="mode" value="test"<?= $s['mode'] === 'test' ? ' checked' : '' ?>><span><b>Пробная партия</b><small>Только отмеченные товары, до <?= AVITO_TEST_LIMIT ?> штук — для проверки перед запуском всего каталога.</small></span></label>
        <label class="av-mode-opt"><input type="radio" name="mode" value="all"<?= $s['mode'] === 'all' ? ' checked' : '' ?>><span><b>Весь каталог</b><small>Все опубликованные товары, кроме отмеченных «Не выгружать» и выключенных категорий.</small></span></label>
      </fieldset>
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
        <?= a_field('no_wb', 'Если у товара нет цены WB', $s['no_wb'], ['type' => 'select', 'options' => ['skip' => 'Не выгружать товар', 'site' => 'Взять «Стоимость» из карточки сайта'], 'attrs' => $dis]) ?>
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
      <?= a_field('desc_intro', 'Текст в начале описания', $s['desc_intro'], ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'placeholder' => 'Например: Новая деталь, отправляем в день заказа.', 'hint' => 'Для всех объявлений. Ссылки Авито запрещает.', 'attrs' => ' maxlength="1000"' . $dis]) ?>
      <p class="a-lbl">Дальше — описание из карточки товара, затем строки:</p>
      <div class="av-checks">
        <?= a_check('desc_sku', 'Артикул', $s['desc_sku']) ?>
        <?= a_check('desc_brand', 'Производитель', $s['desc_brand']) ?>
        <?= a_check('desc_oem', 'Номер детали', $s['desc_oem']) ?>
        <?= a_check('desc_cars', 'Подходит для (марки авто)', $s['desc_cars']) ?>
      </div>
      <?= a_field('desc_footer', 'Текст в конце описания', $s['desc_footer'], ['type' => 'textarea', 'rows' => 3, 'optional' => true, 'placeholder' => 'Например: Поможем подобрать деталь по VIN — напишите в сообщения.', 'attrs' => ' maxlength="2000"' . $dis]) ?>
    </section>

    <section class="a-card" id="av-fields">
      <h2>Поля карточки → поля Авито</h2>
      <p class="a-muted">Откуда брать значения для полей Авито. «Автоматически» подходит для большинства товаров.</p>
      <div class="a-grid2">
        <?= a_field('oem_source', 'Номер детали OEM', $s['oem_source'], ['type' => 'select', 'options' => $oemOpts, 'hint' => 'Авито принимает цифры, латиницу и дефис, до 50 знаков.', 'attrs' => $dis]) ?>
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
        <tr><td>К каким машинам подходит</td><td>Совместимые автомобили (CompatibleCars) и строка «Подходит для» в описании</td></tr>
        <tr><td>Фото</td><td>До 10 фото ссылками с сайта (Images)</td></tr>
      </tbody></table>
      <?= a_check('cars', 'Передавать совместимые автомобили', $s['cars'], 'По справочнику автокаталога Авито: марка, модель, поколение. До 20 машин в объявлении.') ?>
      <?= a_check('compat_all', 'Модель без поколения — все поколения', $s['compat_all'], 'Если поколение не указано (например, «Duster» без годов), передавать все поколения модели. Выключено — такая машина остаётся только в описании.') ?>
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
    <h2>Профиль автозагрузки Авито</h2>
    <p>Адрес файла с товарами для Авито:</p>
    <p class="av-url"><code><?= h(avito_feed_url()) ?></code> <button type="button" class="a-btn a-btn-ghost a-btn-sm" data-copy="<?= h(avito_feed_url()) ?>" data-copy-msg="Адрес файла скопирован"><?= a_icon('copy') ?><span>Скопировать</span></button> <a class="a-btn a-btn-ghost a-btn-sm" href="/admin/avito/feed" target="_blank" rel="noopener">Открыть файл</a></p>
    <?php if ($prof): ?><p class="a-muted">Подключён <?= h(av_when($prof['at'])) ?> · выгрузка <?= $prof['enabled'] ? 'включена' : 'выключена' ?> · <?= (int)$prof['interval'] === 1 ? 'каждый час' : 'раз в ' . (int)$prof['interval'] . ' ч' ?> · файлов в профиле: <?= (int)$prof['feeds'] ?></p><?php endif; ?>
    <?php if ($owner): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <?php if (!$prof): ?><label class="av-chk"><input type="checkbox" name="agree" value="1"> Принимаю <a href="https://support.avito.ru/articles/203867776" target="_blank" rel="noopener">правила автозагрузки Авито</a> — нужно, когда профиль создаётся впервые</label><?php endif; ?>
      <div class="av-btns"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= $prof ? 'Обновить профиль' : 'Подключить файл к Авито' ?></button></div>
      <p class="a-hint">Другие файлы в профиле Авито сохраняются. Расписание, включение выгрузки и почта для отчётов берутся из настроек выше.</p>
    </form>
    <?php endif; ?>
  </section>
  <?php
  a_foot();
  return;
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
      $in = (array)($_POST['cat'][$id] ?? []);
      $leaf = (string)($in['leaf'] ?? '');
      $r = ['leaf' => isset($leaves[$leaf]) ? $leaf : null, 'choose' => [], 'off' => empty($in['on']) || $leaf === '', 'discount' => null, 'guess' => false];
      if ($r['leaf']) foreach ($leaves[$leaf]['choose'] as $f) {
        $v = (string)($in['choose'][$f['tag']] ?? '');
        if ($v !== '' && in_array($v, $f['values'], true)) $r['choose'][$f['tag']] = $v;
        elseif (!$r['off']) $errs[] = '«' . $c['name'] . '»: выберите «' . $f['label'] . '».';
      }
      try { $r['discount'] = avito_discount_value($in['discount'] ?? ''); } catch (DomainException $e) { $errs[] = '«' . $c['name'] . '»: ' . $e->getMessage(); }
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
  $leafOpts = av_alpha(array_map(fn($l) => ['name' => $l['path'], 'slug' => $l['slug']], $leaves));
  a_head('Авито · Категории', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Категории сайта → разделы Авито «Запчасти и аксессуары»</p></div>
    <?php if (is_owner()): ?><div class="a-head-btns"><button class="a-btn a-btn-primary" type="submit" form="av-cats">Сохранить</button></div><?php endif; ?></div>
  <?= av_tabs('/categories') ?>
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
          <div class="av-cat-name"><b><?= h($c['name']) ?></b><small><?= av_n($n, 'товар', 'товара', 'товаров') ?><?= !$c['published'] ? ' · скрыта на сайте' : '' ?></small><?php if (!$r['leaf'] && ($note = avito_cat_note($c['name']))): ?><small class="av-cat-note"><?= h($note) ?></small><?php endif; ?></div>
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
    <ul class="av-log"><?php foreach ($runs as $r): ?><li class="<?= $r['error'] ? 'is-err' : '' ?>"><time><?= h(av_when($r['at'])) ?></time><span><b><?= h(['test' => 'Пробная загрузка', 'manual' => 'Загрузка вручную', 'auto' => 'Автоматически'][$r['kind']] ?? $r['kind']) ?></b> · объявлений в файле: <?= (int)$r['ads'] ?> · <?= h($r['result']) ?><?php if ($r['error']): ?><br><?= h($r['error']) ?><?php endif; ?></span></li><?php endforeach; ?></ul>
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
$cat = avito_catalog();
$cats = categories_all(false);
$f = [
  'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100),
  'st' => (string)($_GET['st'] ?? ''),
  'cat' => (int)($_GET['cat'] ?? 0),
  'sort' => (string)($_GET['sort'] ?? ''),
];
$counts = ['ready' => 0, 'feed' => 0, 'active' => 0, 'review' => 0, 'wait' => 0, 'rejected' => 0, 'off' => 0, 'problem' => 0];
$rows = [];
$qn = norm_code($f['q']); $ql = mb_strtolower($f['q']);
foreach ($cat as $id => $row) {
  $st = avito_status($row); $row['st'] = $st;
  if ($row['in_feed']) $counts['feed']++;
  if (isset($counts[$st['k']]) && $st['k'] !== 'problem') $counts[$st['k']]++;
  $row['ready_all'] = in_array($row['reason'], ['', 'Не в пробной партии'], true); // попадёт в файл в режиме «Весь каталог»
  $row['broken'] = $row['ready_all'] && $row['problems'];
  if ($row['broken']) $counts['problem']++;
  if ($row['ready_all'] && !$row['problems']) $counts['ready']++;
  if ($f['q'] !== '' && !str_contains(norm_code($row['p']['sku']), $qn) && !str_contains(mb_strtolower($row['p']['name']), $ql) && !str_contains(norm_code((string)$row['p']['oem']), $qn)) continue;
  if ($f['cat'] && (int)$row['p']['category_id'] !== $f['cat']) continue;
  $ok = match ($f['st']) {
    '' => (int)$row['p']['published'] || (int)$row['item']['avito_id'],
    'feed' => $row['in_feed'], 'test' => (int)$row['item']['test'], 'excluded' => (int)$row['item']['excluded'],
    'nowb' => $row['price']['wb'] === null && (int)$row['p']['published'],
    'own' => $row['item']['discount'] !== null || $row['item']['price_fixed'] !== null,
    'problem' => $row['broken'],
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
$per = 30;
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
$check = setting_raw('avito_check');
$waitTitle = $wait ? 'Авито разрешает загрузку раз в час. Можно через ' . ceil($wait / 60) . ' мин.' : '';
a_head('Авито', '/avito');
?>
<div class="a-page-head"><div><h1>Авито</h1>
  <p class="a-muted"><?= $s['mode'] === 'test' ? 'Пробная партия: ' . $testN . ' из ' . AVITO_TEST_LIMIT : 'Весь каталог' ?> · автоматическая выгрузка <?= $s['enabled'] ? ((int)$s['interval'] === 1 ? 'каждый час' : 'раз в ' . (int)$s['interval'] . ' ч') : 'выключена' ?></p></div>
  <div class="a-head-btns">
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="sync"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-tone a-tone-sky" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('clock') ?><span>Обновить статусы</span></button></form>
    <?php if ($s['mode'] === 'test'): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="test_upload"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() && !$wait && $testN ? '' : ' disabled' ?> title="<?= h($waitTitle ?: ($testN ? '' : 'Сначала добавьте товары в пробную партию')) ?>"><?= a_icon('external') ?><span>Выгрузить пробную партию</span></button></form>
    <?php else: ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="upload"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() && !$wait ? '' : ' disabled' ?> data-confirm="Запустить загрузку всего каталога на Авито сейчас?" title="<?= h($waitTitle) ?>"><?= a_icon('external') ?><span>Загрузить сейчас</span></button></form>
    <?php endif; ?>
  </div></div>
<?= av_tabs('') ?>

<?php if ($check && $check['error']): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($check['error']) ?> <a href="/admin/avito/settings#av-keys">Проверить снова</a></span></div><?php endif; ?>

<details class="a-card av-steps"<?= $stepsDone < count($steps) ? ' open' : '' ?>>
  <summary><b>Запуск по шагам</b><span class="a-muted"><?= $stepsDone ?> из <?= count($steps) ?> готово</span><?= a_icon('chevron-r') ?></summary>
  <ol>
    <?php foreach ($steps as $i => [$t, $done, $link, $hint]): ?>
      <li class="<?= $done ? 'is-done' : '' ?>"><a href="<?= h($link) ?>"><span class="av-step-n" aria-hidden="true"><?= $done ? a_icon('check') : $i + 1 ?></span><span><b><?= h($t) ?></b><small><?= h($done ? 'Готово' : $hint) ?></small></span></a></li>
    <?php endforeach; ?>
  </ol>
</details>
<?php if ($wait): ?><p class="a-muted av-wait">Загрузку вручную можно запустить через <?= ceil($wait / 60) ?> мин — Авито разрешает не чаще раза в час.</p><?php endif; ?>

<div class="a-stats av-stats">
  <?php foreach ([
    ['ready', 'Готовы к выгрузке', $counts['ready'], 'из ' . $pubN . ' на сайте'],
    ['feed', 'В файле для Авито', $counts['feed'], $s['mode'] === 'test' ? 'пробная партия' : 'весь каталог'],
    ['active', 'Опубликовано', $counts['active'], $sync && empty($sync['error']) ? 'на ' . av_when($sync['at']) : 'статусы ещё не получали'],
    ['review', 'Ждут Авито', $counts['review'] + $counts['wait'], 'в очереди или на проверке'],
    ['rejected', 'Отклонено', $counts['rejected'], 'причина в строке'],
    ['problem', 'Не готово', $counts['problem'], 'нет цены WB, бренда или страны'],
  ] as [$k, $t, $n, $sub2]): ?>
  <a class="a-stat<?= $f['st'] === $k ? ' is-hot' : '' ?>" href="<?= h($href(['st' => $f['st'] === $k ? null : $k, 'page' => null])) ?>"<?= $f['st'] === $k ? ' aria-current="true"' : '' ?>><small><?= h($t) ?></small><b><?= $n ?></b><span><?= h($sub2) ?></span></a>
  <?php endforeach; ?>
</div>

<form class="a-filters av-filters" method="get" action="/admin/avito">
  <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Артикул, OEM или название" aria-label="Поиск"></label>
  <select name="st" aria-label="Статус"><?php foreach (['' => 'Все товары сайта', 'ready' => 'Готовы к выгрузке', 'feed' => 'В файле для Авито', 'test' => 'Пробная партия', 'active' => 'Опубликовано', 'review' => 'На проверке', 'rejected' => 'Отклонено', 'off' => 'Снято', 'problem' => 'Не готово', 'out' => 'Не выгружаются', 'excluded' => 'Отмечены «Не выгружать»', 'nowb' => 'Без цены WB', 'own' => 'Своя скидка или цена'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['st'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <select name="cat" aria-label="Категория"><option value="">Все категории</option><?php foreach (av_alpha($cats) as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $f['cat'] === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
  <select name="sort" aria-label="Порядок"><?php foreach (['' => 'Как в каталоге', 'name' => 'По названию', 'price_desc' => 'Сначала дорогие', 'price_asc' => 'Сначала дешёвые', 'updated' => 'Недавно обновлённые'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <button class="a-btn a-btn-primary" type="submit">Показать</button>
  <?php if ($query): ?><a class="a-btn a-btn-ghost" href="/admin/avito">Сбросить</a><?php endif; ?>
</form>

<form id="av-bulk" class="a-card av-bulk" method="post" action="/admin/avito/act" data-avito-bulk>
  <?= csrf_field() ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
  <input type="hidden" name="filter_ids" value="<?= h(implode(',', array_keys($rows))) ?>">
  <div class="av-bulk-sel">
    <label class="av-chk"><input type="checkbox" data-avito-all> Все на странице</label>
    <label class="av-chk"><input type="radio" name="scope" value="selected" checked> Отмеченные: <output data-avito-count>0</output></label>
    <label class="av-chk"><input type="radio" name="scope" value="filter"> Все по фильтру: <?= $total ?></label>
  </div>
  <div class="av-bulk-do">
    <label class="av-bulk-op"><span class="a-lbl">Действие</span><select name="op" data-avito-op>
      <option value="discount">Задать скидку</option>
      <option value="discount_reset">Снять свою скидку</option>
      <option value="price_reset">Снять свою цену и название</option>
      <option value="test_add">Добавить в пробную партию</option>
      <option value="test_remove">Убрать из пробной партии</option>
      <option value="include">Выгружать на Авито</option>
      <option value="exclude">Не выгружать на Авито</option>
    </select></label>
    <div class="av-bulk-disc" data-avito-op-discount><label for="av-bulk-discount" class="a-lbl">Скидка, %</label><div class="discount-step"><input id="av-bulk-discount" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div>
    <button class="a-btn a-btn-primary" type="submit">Применить</button>
  </div>
</form>

<p class="a-muted av-count"><?= av_n($total, 'товар', 'товара', 'товаров') ?><?= $pages > 1 ? ' · страница ' . $page . ' из ' . $pages : '' ?><?php if ($feedMeta): ?> · файл для Авито собран <?= h(av_when($feedMeta['at'])) ?> · <a href="/admin/avito/feed" target="_blank" rel="noopener">открыть файл</a><?php endif; ?></p>
<?php if (!$pageRows): ?>
  <div class="a-card a-empty"><p><?= $query ? 'Ничего не нашли.' : 'Каталог пуст.' ?></p><?php if ($query): ?><a class="a-btn a-btn-soft" href="/admin/avito">Сбросить фильтры</a><?php endif; ?></div>
<?php else: ?>
<div class="av-list-head" aria-hidden="true"><span></span><span>Товар</span><span>Статус на Авито</span><span>Цена и выгрузка</span></div>
<ul class="av-list" data-avito-rows data-rounding="<?= (int)$s['rounding'] ?>">
  <?php foreach ($pageRows as $row) echo av_row($row, $cats, $selfHref); ?>
</ul>
<?php endif; ?>
<?php if ($pages > 1): ?><nav class="av-pages" aria-label="Страницы"><?php if ($page > 1): ?><a href="<?= h($href(['page' => $page - 1 > 1 ? $page - 1 : null])) ?>" aria-label="Предыдущая страница">‹</a><?php endif; ?><?php for ($i = 1; $i <= $pages; $i++): if ($i > 1 && $i < $pages && abs($i - $page) > 2) { if ($i === 2 || $i === $pages - 1) echo '<span>…</span>'; continue; } ?><a href="<?= h($href(['page' => $i > 1 ? $i : null])) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?><?php if ($page < $pages): ?><a href="<?= h($href(['page' => $page + 1])) ?>" aria-label="Следующая страница">›</a><?php endif; ?></nav><?php endif; ?>
<?php a_foot();
