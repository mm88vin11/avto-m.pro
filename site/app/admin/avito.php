<?php
/** Раздел «Авито»: объявления (цены, скидки, пробная партия, исключения, статусы), настройки, категории, история. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

$sub = $a[1] ?? '';
$s = avito_settings();
$back = function (string $fallback = '/admin/avito') {
  $to = (string)($_POST['back'] ?? '');
  return strpos($to, '/admin/avito') === 0 && !preg_match('~[\r\n]~', $to) ? $to : $fallback;
};
$ajax = ($_SERVER['HTTP_X_AVITO'] ?? '') === '1';

/* ---------- вкладки ---------- */
function av_tabs(string $on): string {
  $tabs = ['' => 'Объявления', '/categories' => 'Категории', '/settings' => 'Настройки', '/history' => 'История загрузок'];
  $o = '<nav class="a-tabs av-tabs" aria-label="Разделы Авито">';
  foreach ($tabs as $p => $t) $o .= '<a href="/admin/avito' . $p . '"' . ($p === $on ? ' aria-current="page"' : '') . '>' . h($t) . '</a>';
  return $o . '</nav>';
}
function av_when(?string $at): string { return $at ? ru_date($at) : '—'; }
function av_pct($v): string { return rtrim(rtrim(number_format((float)$v, 2, ',', ''), '0'), ','); }

/** Строка списка объявлений */
function av_row(array $row, array $cats, string $back): string {
  $p = $row['p']; $it = $row['item']; $pr = $row['price']; $st = avito_status($row);
  $ph = $p['photos'][0] ?? null; $id = (int)$p['id'];
  $title = avito_title($p, $it);
  ob_start(); ?>
  <li class="av-row" id="av-<?= $id ?>" data-id="<?= $id ?>" data-wb="<?= h($pr['wb'] ?? '') ?>" data-base="<?= h($pr['base'] ?? '') ?>">
    <input type="checkbox" form="av-bulk" name="ids[]" value="<?= $id ?>" aria-label="Выбрать <?= h($p['sku']) ?>">
    <a class="av-img" href="/admin/products/<?= $id ?>"><?php if ($ph): ?><img src="<?= h(img_url($ph, 400)) ?>" alt="" loading="lazy"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
    <div class="av-main">
      <b title="<?= h($p['name']) ?>"><?= h($title) ?></b>
      <small><span><?= h($p['sku']) ?></span><span><?= h($cats[$p['category_id']]['name'] ?? 'без категории') ?></span><?php if ((int)$it['test']): ?><span class="av-tag">Пробная партия</span><?php endif; ?><?php if ((int)$it['excluded']): ?><span class="av-tag av-tag-off">Не выгружать</span><?php endif; ?></small>
      <p class="av-status"><span class="a-pill a-pill-<?= h($st['pill']) ?>"><?= h($st['label']) ?></span>
        <?php if ($it['avito_url']): ?><a href="<?= h($it['avito_url']) ?>" target="_blank" rel="noopener">Объявление на Авито <?= a_icon('external') ?></a><?php endif; ?>
        <?php if ($it['feed_at']): ?><small>Обновлено <?= h(av_when($it['feed_at'])) ?></small><?php endif; ?></p>
      <?php if ($st['why']): ?><p class="av-why<?= in_array($st['k'], ['rejected', 'problem'], true) ? ' is-err' : '' ?>"><?= h($st['why']) ?></p><?php endif; ?>
      <?php if ($st['k'] === 'out' && $row['problems'] && $row['reason'] === 'Не в пробной партии'): ?><p class="av-why is-err">Не готово: <?= h(implode('; ', $row['problems'])) ?></p><?php endif; ?>
      <?php foreach ($row['warnings'] as $w): ?><p class="av-why"><?= h($w) ?></p><?php endforeach; ?>
    </div>
    <form class="av-price" method="post" action="/admin/avito/act" data-avito-row>
      <?= csrf_field() ?><input type="hidden" name="act" value="row"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= h($back . '#av-' . $id) ?>">
      <dl class="av-calc">
        <div><dt>Цена WB</dt><dd><?= $pr['wb'] !== null ? h(fmt_price($pr['wb'])) : '<span class="a-muted">нет</span>' ?></dd></div>
        <div><dt>Скидка, %</dt><dd><div class="discount-step"><input name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $it['discount'] !== null ? h(av_pct($it['discount'])) : '' ?>" placeholder="<?= h(av_pct($pr['discount'])) ?>" aria-label="Скидка для Авито, %" title="Пусто — скидка <?= h($pr['discount_from'] ?: 'общая') ?>" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></dd></div>
        <div class="av-total"><dt>На Авито</dt><dd><output data-avito-total><?= $pr['price'] !== null ? h(fmt_price($pr['price'])) : '—' ?></output></dd></div>
      </dl>
      <details class="av-more"><summary>Своя цена и название</summary>
        <label>Своя цена для Авито, ₽<input name="price_fixed" inputmode="numeric" value="<?= $it['price_fixed'] ? (int)$it['price_fixed'] : '' ?>" placeholder="Пусто — от цены WB"></label>
        <label>Название на Авито, до 50 знаков<input name="title" maxlength="50" value="<?= h((string)$it['title']) ?>" placeholder="<?= h($title) ?>"></label>
      </details>
      <div class="av-acts">
        <button class="a-btn a-btn-tone a-tone-mint a-btn-sm" type="submit">Сохранить</button>
        <button class="a-btn a-btn-soft a-btn-sm" type="submit" name="toggle" value="test"><?= (int)$it['test'] ? 'Убрать из пробной' : 'В пробную партию' ?></button>
        <button class="a-btn a-btn-ghost a-btn-sm" type="submit" name="toggle" value="excluded"><?= (int)$it['excluded'] ? 'Выгружать' : 'Не выгружать' ?></button>
      </div>
      <small class="av-row-msg" role="status" data-avito-msg></small>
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
        avito_items([$id]);
        $toggle = (string)($_POST['toggle'] ?? '');
        if ($toggle === 'test') {
          $on = !(int)q_val('SELECT test FROM avito_items WHERE product_id=?', [$id]);
          if ($on && (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1') >= AVITO_TEST_LIMIT) throw new DomainException('В пробной партии уже ' . AVITO_TEST_LIMIT . ' товаров — это предел для проверки.');
          q('UPDATE avito_items SET test=? WHERE product_id=?', [$on ? 1 : 0, $id]);
          $msg = $on ? 'Добавлен в пробную партию.' : 'Убран из пробной партии.';
        } elseif ($toggle === 'excluded') {
          $on = !(int)q_val('SELECT excluded FROM avito_items WHERE product_id=?', [$id]);
          q('UPDATE avito_items SET excluded=? WHERE product_id=?', [$on ? 1 : 0, $id]);
          $msg = $on ? 'Не будет выгружаться на Авито.' : 'Снова выгружается.';
        } else {
          $disc = avito_discount_value($_POST['discount'] ?? '');
          $fixed = trim(num_clean((string)($_POST['price_fixed'] ?? '')));
          if ($fixed !== '' && (!ctype_digit($fixed) || (int)$fixed < 1 || (int)$fixed > 10000000)) throw new DomainException('Своя цена — целое число рублей.');
          $title = trim(preg_replace('~\s+~u', ' ', (string)($_POST['title'] ?? '')));
          if (mb_strlen($title) > AVITO_TITLE_MAX) throw new DomainException('Название на Авито — до 50 знаков.');
          q('UPDATE avito_items SET discount=?, price_fixed=?, title=? WHERE product_id=?', [$disc, $fixed === '' ? null : (int)$fixed, $title === '' ? null : $title, $id]);
          $msg = 'Сохранено. На Авито уйдёт при следующей загрузке.';
        }
        avito_touch();
        if ($ajax) {
          $cat = avito_catalog();
          json_out(['ok' => true, 'msg' => $msg, 'html' => av_row($cat[$id], categories_all(false), (string)preg_replace('~#.*$~', '', $back()))]);
        }
        break;
      }
      case 'bulk': {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        if (($_POST['scope'] ?? '') === 'filter') $ids = array_map('intval', explode(',', (string)($_POST['filter_ids'] ?? '')));
        $ids = array_values(array_filter($ids));
        if (!$ids) throw new DomainException('Отметьте товары.');
        avito_items($ids);
        $in = implode(',', $ids);
        $op = (string)($_POST['op'] ?? '');
        switch ($op) {
          case 'test_add':
            $free = AVITO_TEST_LIMIT - (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1');
            $add = array_column(q_all("SELECT product_id FROM avito_items WHERE test=0 AND product_id IN ($in) LIMIT " . max(0, $free)), 'product_id');
            if (!$add) throw new DomainException('В пробной партии уже ' . AVITO_TEST_LIMIT . ' товаров. Уберите лишние, чтобы добавить новые.');
            q('UPDATE avito_items SET test=1 WHERE product_id IN (' . implode(',', array_map('intval', $add)) . ')');
            $msg = 'В пробную партию добавлено: ' . count($add) . '.' . (count($add) < count($ids) ? ' Остальные не поместились — предел ' . AVITO_TEST_LIMIT . '.' : '');
            break;
          case 'test_remove': q("UPDATE avito_items SET test=0 WHERE product_id IN ($in)"); $msg = 'Убраны из пробной партии.'; break;
          case 'exclude': q("UPDATE avito_items SET excluded=1 WHERE product_id IN ($in)"); $msg = 'Отмечены «Не выгружать на Авито»: ' . count($ids) . '.'; break;
          case 'include': q("UPDATE avito_items SET excluded=0 WHERE product_id IN ($in)"); $msg = 'Снова выгружаются: ' . count($ids) . '.'; break;
          case 'discount':
            $d = avito_discount_value($_POST['discount'] ?? '');
            if ($d === null) throw new DomainException('Укажите скидку.');
            q("UPDATE avito_items SET discount=? WHERE product_id IN ($in)", [$d]);
            $msg = 'Скидка ' . av_pct($d) . ' % сохранена для ' . count($ids) . ' ' . plural(count($ids), 'товара', 'товаров', 'товаров') . '.';
            break;
          case 'discount_reset': q("UPDATE avito_items SET discount=NULL WHERE product_id IN ($in)"); $msg = 'Своя скидка снята — действует скидка категории или общая.'; break;
          case 'price_reset': q("UPDATE avito_items SET price_fixed=NULL WHERE product_id IN ($in)"); $msg = 'Своя цена снята — цена считается от WB.'; break;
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
          if (!$n) throw new DomainException('Добавьте в пробную партию 1–' . AVITO_TEST_LIMIT . ' товаров.');
          if ($s['mode'] !== 'test') avito_settings_save(['mode' => 'test']);
        }
        avito_catalog_reset();
        $f = avito_upload($act === 'test_upload' ? 'test' : 'manual');
        $msg = 'Загрузка запущена: в файле ' . $f['count'] . ' ' . plural($f['count'], 'объявление', 'объявления', 'объявлений') . '. Авито обработает его в течение нескольких минут — затем нажмите «Обновить статусы».';
        break;
      case 'sync':
        $r = avito_sync_statuses();
        if ($r['error']) { $msg = $r['error']; $kind = 'err'; }
        else $msg = 'Статусы обновлены: ' . $r['items'] . ' ' . plural($r['items'], 'объявление', 'объявления', 'объявлений') . '.';
        break;
      case 'rebuild':
        $f = avito_feed_build();
        $msg = 'Файл пересобран: ' . $f['count'] . ' ' . plural($f['count'], 'объявление', 'объявления', 'объявлений') . '.';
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
    if (!$e instanceof DomainException) log_err('avito admin: ' . $e->getMessage());
    if ($ajax) json_out(['ok' => false, 'msg' => $msg], 400);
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

/* ================= настройки ================= */
if ($sub === 'settings') {
  $err = [];
  if (a_require_post()) {
    if (!is_owner()) { flash('Настройки Авито меняет владелец.', 'err'); redirect('/admin/avito/settings'); }
    $in = $_POST;
    $patch = [];
    $cid = trim((string)($in['client_id'] ?? ''));
    if ($cid !== '' && !preg_match('~^[A-Za-z0-9_-]{6,100}$~', $cid)) $err[] = 'client_id — латинские буквы и цифры, как в кабинете Авито.';
    $patch['client_id'] = $cid;
    $sec = trim((string)($in['client_secret'] ?? ''));
    if ($sec !== '') { if (!preg_match('~^[A-Za-z0-9_-]{10,200}$~', $sec)) $err[] = 'client_secret — латинские буквы и цифры, как в кабинете Авито.'; else $patch['secret'] = avito_secret_enc($sec); }
    if (!empty($in['secret_clear'])) $patch['secret'] = '';
    $patch['enabled'] = !empty($in['enabled']);
    $patch['mode'] = ($in['mode'] ?? '') === 'all' ? 'all' : 'test';
    $iv = (int)($in['interval'] ?? 3); $patch['interval'] = in_array($iv, [1, 2, 3, 4, 6, 8, 12, 24], true) ? $iv : 3;
    foreach (['address' => 256, 'phone' => 40, 'manager' => 40, 'report_email' => 120] as $k => $max) {
      $v = trim(preg_replace('~\s+~u', ' ', (string)($in[$k] ?? '')));
      if (mb_strlen($v) > $max) $err[] = 'Слишком длинное значение: ' . $k . '.';
      $patch[$k] = $v;
    }
    if ($patch['report_email'] !== '' && !filter_var($patch['report_email'], FILTER_VALIDATE_EMAIL)) $err[] = 'Почта для отчётов Авито указана неверно.';
    if ($patch['phone'] !== '' && strlen(preg_replace('~\D~', '', $patch['phone'])) < 10) $err[] = 'Телефон — с кодом города или оператора.';
    $pick = fn($k, $opts, $def) => in_array($in[$k] ?? '', $opts, true) ? $in[$k] : $def;
    $patch['contact_method'] = $pick('contact_method', ['По телефону и в сообщениях', 'По телефону', 'В сообщениях'], 'По телефону и в сообщениях');
    $patch['condition'] = $pick('condition', ['Новое', 'Б/у'], 'Новое');
    $patch['ad_type'] = $pick('ad_type', ['Товар приобретен на продажу', 'Товар от производителя'], 'Товар приобретен на продажу');
    $patch['availability'] = $pick('availability', ['auto', 'В наличии', 'Под заказ'], 'auto');
    $patch['no_wb'] = $pick('no_wb', ['skip', 'site'], 'skip');
    $patch['rounding'] = (int)$pick('rounding', ['1', '10', '50', '100'], '1');
    $patch['delivery'] = array_values(array_intersect((array)($in['delivery'] ?? []), avito_delivery_options()));
    $c = trim((string)($in['country'] ?? ''));
    $patch['country'] = $c === '' ? '' : avito_country($c);
    if ($c !== '' && $patch['country'] === '') $err[] = 'Страны «' . $c . '» нет в справочнике Авито.';
    try { $patch['discount'] = avito_discount_value($in['discount'] ?? '0') ?? 0; } catch (DomainException $e) { $err[] = $e->getMessage(); }
    $patch['compat_all'] = !empty($in['compat_all']);
    $patch['site_link'] = !empty($in['site_link']);
    $bm = [];
    foreach ((array)($in['brand_map'] ?? []) as $site => $val) {
      $val = trim((string)$val); if ($val === '') continue;
      $ok = null; foreach (avito_ref('brands')['values'] ?? [] as $v) if (mb_strtolower($v) === mb_strtolower($val)) { $ok = $v; break; }
      if ($ok === null) $err[] = 'Бренда «' . $val . '» нет в справочнике Авито.'; else $bm[(string)$site] = $ok;
    }
    $patch['brand_map'] = $bm;
    if (!$err) {
      $was = avito_settings();
      avito_settings_save($patch);
      avito_log('Настройки сохранены' . ($was['mode'] !== $patch['mode'] ? ': режим — ' . ($patch['mode'] === 'all' ? 'весь каталог' : 'пробная партия') : '') . ($was['enabled'] !== $patch['enabled'] ? ', выгрузка ' . ($patch['enabled'] ? 'включена' : 'выключена') : '') . '.');
      $note = '';
      if (avito_configured() && setting_raw('avito_profile') && ($was['enabled'] !== $patch['enabled'] || (int)$was['interval'] !== $patch['interval'] || $was['mode'] !== $patch['mode'])) {
        try { avito_catalog_reset(); avito_profile_connect(false); $note = ' Профиль Авито обновлён.'; } catch (Throwable $e) { $note = ' Профиль Авито не обновился: ' . avito_human_error($e); }
      }
      if (isset($patch['secret']) && $patch['secret'] !== '' || $cid !== $was['client_id']) {
        delete_avito_token();
        if (avito_configured()) { $r = avito_check(); $note .= $r['error'] ? ' Проверка: ' . $r['error'] : ' Ключи проверены — подключение работает.'; }
      }
      flash(h('Настройки сохранены.' . $note), str_contains($note, 'не ') || str_contains($note, 'Проверка:') ? 'warn' : 'ok');
      redirect('/admin/avito/settings');
    }
    $s = array_replace($s, $patch);
  }
  $check = setting_raw('avito_check');
  $prof = setting_raw('avito_profile');
  $brandsUsed = q_all('SELECT b.name, COUNT(*) n FROM products p JOIN brands b ON b.id=p.brand_id WHERE p.published=1 GROUP BY b.id ORDER BY n DESC');
  a_head('Авито · Настройки', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Ключи, расписание, цены и значения по умолчанию для объявлений</p></div></div>
  <?= av_tabs('/settings') ?>
  <?php foreach ($err as $e): ?><div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($e) ?></span></div><?php endforeach; ?>
  <?php if (!is_owner()): ?><div class="a-flash a-flash-warn"><?= a_icon('lock') ?><span>Настройки Авито меняет владелец. Вам доступен просмотр.</span></div><?php endif; ?>

  <section class="a-card" id="av-connect">
    <h2>Подключение</h2>
    <?php if ($check): ?>
      <div class="av-check <?= $check['error'] ? 'is-err' : 'is-ok' ?>" role="status">
        <?= a_icon($check['error'] ? 'alert' : 'check-circle') ?>
        <div><b><?= $check['error'] ? 'Есть проблема' : 'Подключение работает' ?></b>
          <?php if ($check['account']): ?><p>Аккаунт Авито: <?= h($check['account']['name'] ?: 'без названия') ?> · № <?= h((string)$check['account']['id']) ?><?php if ($check['account']['profile_url']): ?> · <a href="<?= h($check['account']['profile_url']) ?>" target="_blank" rel="noopener">профиль</a><?php endif; ?></p><?php endif; ?>
          <?php if ($check['error']): ?><p><?= h($check['error']) ?></p><?php elseif ($check['autoload']): ?><p>Автозагрузка доступна<?= $check['profile'] ? ', профиль автозагрузки найден' : ', профиль будет создан при подключении файла' ?>.</p><?php endif; ?>
          <small class="a-muted">Проверено <?= h(av_when($check['checked_at'])) ?></small></div>
      </div>
    <?php endif; ?>
    <form method="post" action="/admin/avito/act" class="av-inline"><?= csrf_field() ?><input type="hidden" name="act" value="check"><input type="hidden" name="back" value="/admin/avito/settings">
      <button class="a-btn a-btn-soft" type="submit"<?= avito_configured() ? '' : ' disabled' ?>>Проверить подключение</button></form>
  </section>

  <form method="post" action="/admin/avito/settings" class="av-settings">
    <?= csrf_field() ?>
    <fieldset class="a-card"<?= is_owner() ? '' : ' disabled' ?>>
      <legend><h2>Ключи API</h2></legend>
      <p class="a-muted">Кабинет Авито → «Для профессионалов» → «API» (или avito.ru/professionals/api). Ключи хранятся в базе сайта, секрет — в зашифрованном виде и в форму не выводится.</p>
      <div class="a-grid2">
        <?= a_field('client_id', 'client_id', $s['client_id'], ['attrs' => ' autocomplete="off" spellcheck="false"']) ?>
        <?= a_field('client_secret', 'client_secret', '', ['type' => 'password', 'placeholder' => $s['secret'] ? 'Сохранён — введите новый, чтобы заменить' : 'Вставьте секрет', 'attrs' => ' autocomplete="new-password" spellcheck="false"']) ?>
      </div>
      <?php if (cfg('avito_client_id')): ?><p class="a-hint">Ключи заданы в app/config.php — они важнее значений из этой формы.</p><?php endif; ?>
    </fieldset>

    <fieldset class="a-card"<?= is_owner() ? '' : ' disabled' ?>>
      <legend><h2>Выгрузка</h2></legend>
      <?= a_check('enabled', 'Автоматическая выгрузка включена', $s['enabled'], 'Авито забирает файл сам по расписанию. Выключено — объявления не меняются, ручная загрузка остаётся доступной.') ?>
      <div class="av-mode" role="radiogroup" aria-label="Что выгружать">
        <label class="av-mode-opt"><input type="radio" name="mode" value="test"<?= $s['mode'] === 'test' ? ' checked' : '' ?>><span><b>Пробная партия</b><small>Только отмеченные товары, до <?= AVITO_TEST_LIMIT ?> штук. Для проверки перед запуском всего каталога.</small></span></label>
        <label class="av-mode-opt"><input type="radio" name="mode" value="all"<?= $s['mode'] === 'all' ? ' checked' : '' ?>><span><b>Весь каталог</b><small>Все опубликованные товары, кроме отмеченных «Не выгружать» и выключенных категорий.</small></span></label>
      </div>
      <?= a_field('interval', 'Как часто Авито забирает файл', (string)$s['interval'], ['type' => 'select', 'options' => [1 => 'Раз в час', 2 => 'Раз в 2 часа', 3 => 'Раз в 3 часа', 4 => 'Раз в 4 часа', 6 => 'Раз в 6 часов', 8 => 'Раз в 8 часов', 12 => 'Раз в 12 часов', 24 => 'Раз в сутки'], 'hint' => 'Авито разрешает загрузку не чаще раза в час.']) ?>
      <?= a_field('report_email', 'Почта для отчётов Авито о загрузках', $s['report_email'], ['type' => 'email', 'optional' => true]) ?>
    </fieldset>

    <fieldset class="a-card"<?= is_owner() ? '' : ' disabled' ?>>
      <legend><h2>Цена на Авито</h2></legend>
      <p class="a-muted">Цена на Авито = цена покупателя на Wildberries минус скидка. Скидку можно задать для товара (в списке объявлений), для категории (вкладка «Категории») или для всех сразу — здесь. Своя цена товара важнее скидок.</p>
      <div class="a-grid3">
        <?= a_field('discount', 'Общая скидка от цены WB, %', av_pct($s['discount']), ['type' => 'number', 'attrs' => ' min="0" max="90" step="any" inputmode="decimal"']) ?>
        <?= a_field('rounding', 'Округлять вниз до', (string)$s['rounding'], ['type' => 'select', 'options' => ['1' => '1 ₽', '10' => '10 ₽', '50' => '50 ₽', '100' => '100 ₽']]) ?>
        <?= a_field('no_wb', 'Если цены WB нет', $s['no_wb'], ['type' => 'select', 'options' => ['skip' => 'Не выгружать товар', 'site' => 'Взять цену сайта']]) ?>
      </div>
    </fieldset>

    <fieldset class="a-card"<?= is_owner() ? '' : ' disabled' ?>>
      <legend><h2>Поля объявления по умолчанию</h2></legend>
      <p class="a-muted">Обязательные поля Авито, которых нет в карточке товара.</p>
      <?= a_field('address', 'Адрес', $s['address'], ['required' => true, 'hint' => 'Как на Авито: город, улица, дом. До 256 знаков.']) ?>
      <div class="a-grid2">
        <?= a_field('phone', 'Контактный телефон', $s['phone'], ['type' => 'tel']) ?>
        <?= a_field('manager', 'Контактное лицо', $s['manager'], ['optional' => true]) ?>
        <?= a_field('contact_method', 'Способ связи', $s['contact_method'], ['type' => 'select', 'options' => array_combine($o = ['По телефону и в сообщениях', 'По телефону', 'В сообщениях'], $o)]) ?>
        <?= a_field('condition', 'Состояние товара', $s['condition'], ['type' => 'select', 'options' => ['Новое' => 'Новое', 'Б/у' => 'Б/у']]) ?>
        <?= a_field('ad_type', 'Вид объявления', $s['ad_type'], ['type' => 'select', 'options' => array_combine($o = ['Товар приобретен на продажу', 'Товар от производителя'], $o)]) ?>
        <?= a_field('availability', 'Доступность', $s['availability'], ['type' => 'select', 'options' => ['auto' => 'По наличию в карточке', 'В наличии' => 'Всегда «В наличии»', 'Под заказ' => 'Всегда «Под заказ»']]) ?>
        <?= a_field('country', 'Страна, если в карточке не указана', $s['country'], ['optional' => true, 'attrs' => ' list="av-countries"', 'hint' => 'Обычно берётся из характеристики «Страна производства». Пусто — Авито укажет «Россия».']) ?>
      </div>
      <datalist id="av-countries"><?php foreach (avito_ref('countries')['values'] ?? [] as $c): ?><option value="<?= h($c) ?>"><?php endforeach; ?></datalist>
      <div class="a-field"><span class="a-lbl">Доставка Авито</span>
        <div class="av-checks"><?php foreach (avito_delivery_options() as $o): ?><label class="av-chk"><input type="checkbox" name="delivery[]" value="<?= h($o) ?>"<?= in_array($o, $s['delivery'], true) ? ' checked' : '' ?>> <?= h($o) ?></label><?php endforeach; ?></div>
        <p class="a-hint">Ничего не отмечено — поле не передаётся, действует настройка доставки в кабинете Авито. Вес и размеры для доставки берутся из габаритов упаковки товара.</p></div>
      <?= a_check('compat_all', 'Совместимость без годов — все поколения модели', $s['compat_all'], 'Авито требует поколение авто. Выключено — передаём только машины с известными годами выпуска, остальные указаны в описании.') ?>
      <?= a_check('site_link', 'Ставить ссылку на объявление в карточку сайта', $s['site_link'], 'Когда объявление опубликовано, на сайте у товара появится кнопка «Авито». Ссылку, заданную вручную, не меняем.') ?>
    </fieldset>

    <fieldset class="a-card"<?= is_owner() ? '' : ' disabled' ?>>
      <legend><h2>Бренды</h2></legend>
      <p class="a-muted">Для новых запчастей Авито требует производителя из своего справочника. Совпадения находятся сами; если бренда нет — укажите похожее значение из справочника Авито.</p>
      <table class="a-table a-table-compact av-brands"><thead><tr><th>Бренд на сайте</th><th>Товаров</th><th>На Авито</th></tr></thead><tbody>
      <?php foreach ($brandsUsed as $b): $auto = avito_brand($b['name']); $mapped = $s['brand_map'][$b['name']] ?? ''; ?>
        <tr><td><?= h($b['name']) ?></td><td><?= (int)$b['n'] ?></td><td>
          <input name="brand_map[<?= h($b['name']) ?>]" value="<?= h($mapped) ?>" placeholder="<?= h($auto ?: 'Нет в справочнике — укажите') ?>" aria-label="Бренд Авито для <?= h($b['name']) ?>" list="av-brand-<?= h(md5($b['name'])) ?>">
          <datalist id="av-brand-<?= h(md5($b['name'])) ?>"><?php foreach (avito_brand_suggest($b['name']) as $v): ?><option value="<?= h($v) ?>"><?php endforeach; ?></datalist>
          <?php if (!$auto && !$mapped): ?><small class="a-err">Без сопоставления товары не выгружаются</small><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </fieldset>
    <?php if (is_owner()): ?><div class="av-save"><button class="a-btn a-btn-primary" type="submit">Сохранить настройки</button></div><?php endif; ?>
  </form>

  <section class="a-card" id="av-profile">
    <h2>Профиль автозагрузки Авито</h2>
    <p>Адрес файла для Авито:</p>
    <p class="av-url"><code><?= h(avito_feed_url()) ?></code> <button type="button" class="a-icon-btn" data-copy="<?= h(avito_feed_url()) ?>" data-copy-msg="Адрес файла скопирован" aria-label="Скопировать адрес файла" title="Скопировать"><?= a_icon('copy') ?></button></p>
    <?php if ($prof): ?><p class="a-muted">Подключён <?= h(av_when($prof['at'])) ?> · выгрузка <?= $prof['enabled'] ? 'включена' : 'выключена' ?> · каждые <?= (int)$prof['interval'] ?> ч · файлов в профиле: <?= (int)$prof['feeds'] ?></p><?php endif; ?>
    <?php if (is_owner()): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="connect"><input type="hidden" name="back" value="/admin/avito/settings#av-profile">
      <label class="av-chk"><input type="checkbox" name="agree" value="1"> Принимаю <a href="https://support.avito.ru/articles/203867776" target="_blank" rel="noopener">правила автозагрузки Авито</a> (нужно, если профиль создаётся впервые)</label>
      <button class="a-btn a-btn-primary" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= $prof ? 'Обновить профиль' : 'Подключить файл к Авито' ?></button>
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
  $cats = categories_all(false);
  if (a_require_post()) {
    if (!is_owner()) { flash('Сопоставление категорий меняет владелец.', 'err'); redirect('/admin/avito/categories'); }
    $save = []; $errs = [];
    foreach ($cats as $id => $c) {
      $in = (array)($_POST['cat'][$id] ?? []);
      $leaf = (string)($in['leaf'] ?? '');
      $r = ['leaf' => isset($leaves[$leaf]) ? $leaf : null, 'choose' => [], 'off' => !empty($in['off']) || $leaf === '', 'discount' => null, 'guess' => false];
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
    flash($errs ? h('Сохранено. Проверьте: ' . implode(' ', array_slice($errs, 0, 5))) : 'Сопоставление категорий сохранено.', $errs ? 'warn' : 'ok');
    redirect('/admin/avito/categories');
  }
  $cnt = []; foreach (q_all('SELECT category_id, COUNT(*) n FROM products WHERE published=1 GROUP BY category_id') as $r) $cnt[(int)$r['category_id']] = (int)$r['n'];
  $saved = setting_raw('avito_cats') !== null;
  a_head('Авито · Категории', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Сопоставление категорий каталога с разделами Авито «Запчасти и аксессуары»</p></div></div>
  <?= av_tabs('/categories') ?>
  <?php if (!$saved): ?><div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span>Разделы подобраны по названиям категорий автоматически. Проверьте их и нажмите «Сохранить» — после этого подсказки больше не меняются.</span></div><?php endif; ?>
  <form method="post" action="/admin/avito/categories" data-avito-cats>
    <?= csrf_field() ?>
    <div class="a-card a-card-flush">
    <ul class="av-cats">
      <?php foreach ($cats as $id => $c): $r = $rules[$id]; $n = $cnt[$id] ?? 0; ?>
      <li class="av-cat<?= $n ? '' : ' is-empty' ?>" data-avito-cat>
        <div class="av-cat-name"><b><?= h($c['name']) ?></b><small><?= $n ?> <?= plural($n, 'товар', 'товара', 'товаров') ?> на сайте<?= !$c['published'] ? ' · категория скрыта' : '' ?></small></div>
        <label>Раздел Авито<select name="cat[<?= $id ?>][leaf]" data-avito-leaf>
          <option value="">Не выгружать</option>
          <?php foreach ($leaves as $slug => $l): ?><option value="<?= h($slug) ?>"<?= $r['leaf'] === $slug ? ' selected' : '' ?>><?= h($l['path']) ?></option><?php endforeach; ?>
        </select></label>
        <?php foreach ($leaves as $slug => $l): foreach ($l['choose'] as $f): ?>
          <label data-avito-for="<?= h($slug) ?>"<?= $r['leaf'] === $slug ? '' : ' hidden' ?>><?= h($f['label']) ?><select name="cat[<?= $id ?>][choose][<?= h($f['tag']) ?>]"<?= $r['leaf'] === $slug ? '' : ' disabled' ?>>
            <option value="">Выберите</option>
            <?php foreach ($f['values'] as $v): ?><option<?= ($r['choose'][$f['tag']] ?? '') === $v && $r['leaf'] === $slug ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
          </select></label>
        <?php endforeach; endforeach; ?>
        <label class="av-cat-disc">Скидка, %<input name="cat[<?= $id ?>][discount]" type="number" min="0" max="90" step="any" inputmode="decimal" value="<?= $r['discount'] !== null ? h(av_pct($r['discount'])) : '' ?>" placeholder="общая"></label>
        <label class="av-chk"><input type="checkbox" name="cat[<?= $id ?>][off]" value="1"<?= $r['off'] ? ' checked' : '' ?>> Не выгружать</label>
      </li>
      <?php endforeach; ?>
    </ul>
    </div>
    <?php if (is_owner()): ?><div class="av-save"><button class="a-btn a-btn-primary" type="submit">Сохранить</button></div><?php endif; ?>
  </form>
  <section class="a-card"><h2>Как поля карточки попадают на Авито</h2>
    <table class="a-table a-table-compact"><tbody>
      <tr><th>Артикул</th><td>В описании и в номере детали, если нет номера производителя</td></tr>
      <tr><th>Номер OEM</th><td>«Номер детали OEM» (Авито: цифры, латиница, дефис, до 50 знаков)</td></tr>
      <tr><th>Бренд</th><td>«Производитель» — по справочнику Авито (сопоставление в «Настройках»)</td></tr>
      <tr><th>Характеристики</th><td>Страна производства → «Страна происхождения», ставка НДС, габариты упаковки → вес и размеры для доставки</td></tr>
      <tr><th>Совместимость</th><td>«Совместимые авто» (марка, модель, поколение по справочнику Авито) и список машин в описании</td></tr>
      <tr><th>Фото</th><td>До 10 фото ссылками с сайта в JPEG</td></tr>
      <tr><th>Наличие</th><td>«Доступность»: в наличии или под заказ</td></tr>
    </tbody></table>
  </section>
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
  a_head('Авито · История', '/avito');
  ?>
  <div class="a-page-head"><div><h1>Авито</h1><p class="a-muted">Загрузки, их результат и журнал</p></div></div>
  <?= av_tabs('/history') ?>
  <section class="a-card">
    <div class="a-card-head"><h2>Загрузки на Авито</h2>
      <form method="post" action="/admin/avito/history"><?= csrf_field() ?><input type="hidden" name="act" value="uploads"><button class="a-btn a-btn-soft a-btn-sm" type="submit"<?= avito_configured() ? '' : ' disabled' ?>>Обновить</button></form></div>
    <?php if (!$up || !$up['list']): ?><p class="a-muted"><?= $up ? 'Авито пока не обрабатывал файл сайта.' : 'Данных ещё нет — нажмите «Обновить» после первой загрузки.' ?></p>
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
    <table class="a-table a-table-compact"><thead><tr><th>Когда</th><th>Что</th><th>Объявлений в файле</th><th>Результат</th></tr></thead><tbody>
      <?php foreach ($runs as $r): ?><tr><td><?= h(av_when($r['at'])) ?></td><td><?= h(['test' => 'Пробная загрузка', 'manual' => 'Загрузка вручную', 'auto' => 'Автоматически'][$r['kind']] ?? $r['kind']) ?></td><td><?= (int)$r['ads'] ?></td><td><?= h($r['result']) ?><?php if ($r['error']): ?><br><small class="a-err"><?= h($r['error']) ?></small><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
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
$counts = ['ready' => 0, 'feed' => 0, 'active' => 0, 'review' => 0, 'wait' => 0, 'rejected' => 0, 'off' => 0, 'problem' => 0, 'test' => 0, 'excluded' => 0, 'nowb' => 0];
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
  if ((int)$row['item']['test']) $counts['test']++;
  if ((int)$row['item']['excluded']) $counts['excluded']++;
  if ($row['price']['wb'] === null && (int)$row['p']['published']) $counts['nowb']++;
  if ($f['q'] !== '' && !str_contains(norm_code($row['p']['sku']), $qn) && !str_contains(mb_strtolower($row['p']['name']), $ql) && !str_contains(norm_code((string)$row['p']['oem']), $qn)) continue;
  if ($f['cat'] && (int)$row['p']['category_id'] !== $f['cat']) continue;
  $ok = match ($f['st']) {
    '' => (int)$row['p']['published'] || (int)$row['item']['avito_id'],
    'feed' => $row['in_feed'], 'test' => (int)$row['item']['test'], 'excluded' => (int)$row['item']['excluded'],
    'nowb' => $row['price']['wb'] === null && (int)$row['p']['published'],
    'own' => $row['item']['discount'] !== null || $row['item']['price_fixed'] !== null,
    'problem' => $row['broken'],
    'ready' => $row['ready_all'] && !$row['problems'],
    default => $st['k'] === $f['st'],
  };
  if ($ok) $rows[$id] = $row;
}
$sortFn = match ($f['sort']) {
  'price_desc' => fn($a, $b) => ($b['price']['price'] ?? -1) <=> ($a['price']['price'] ?? -1),
  'price_asc' => fn($a, $b) => ($a['price']['price'] ?? PHP_INT_MAX) <=> ($b['price']['price'] ?? PHP_INT_MAX),
  'updated' => fn($a, $b) => strcmp((string)$b['item']['feed_at'], (string)$a['item']['feed_at']),
  'name' => fn($a, $b) => strcasecmp($a['p']['name'], $b['p']['name']),
  default => null,
};
if ($sortFn) uasort($rows, $sortFn);
$total = count($rows);
$per = 40;
$pages = max(1, (int)ceil($total / $per));
$page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
$pageRows = array_slice($rows, ($page - 1) * $per, $per, true);
$query = array_filter($f);
$href = fn(array $o = []) => '/admin/avito' . (($qq = http_build_query(array_filter($o + $query))) ? '?' . $qq : '');
$selfHref = $href(['page' => $page > 1 ? $page : null]);
$check = setting_raw('avito_check');
$sync = setting_raw('avito_sync');
$feedMeta = setting_raw('avito_feed');
$wait = avito_upload_wait();
$testN = (int)q_val('SELECT COUNT(*) FROM avito_items WHERE test=1');
$pubN = count(array_filter($cat, fn($r) => (int)$r['p']['published']));
a_head('Авито', '/avito');
?>
<div class="a-page-head" data-avito><div><h1>Авито</h1>
  <p class="a-muted"><?= $s['mode'] === 'test' ? 'Режим: пробная партия — ' . $testN . ' из ' . AVITO_TEST_LIMIT : 'Режим: весь каталог' ?> · выгрузка <?= $s['enabled'] ? 'включена, раз в ' . (int)$s['interval'] . ' ч' : 'выключена' ?></p></div>
  <div class="a-head-btns">
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="sync"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-tone a-tone-sky" type="submit"<?= avito_configured() ? '' : ' disabled' ?>><?= a_icon('clock') ?><span>Обновить статусы</span></button></form>
    <?php if ($s['mode'] === 'test'): ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="test_upload"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() && !$wait && $testN ? '' : ' disabled' ?> title="<?= $wait ? 'Авито разрешает загрузку раз в час. Можно через ' . ceil($wait / 60) . ' мин.' : '' ?>"><?= a_icon('external') ?><span>Выгрузить пробную партию</span></button></form>
    <?php else: ?>
    <form method="post" action="/admin/avito/act"><?= csrf_field() ?><input type="hidden" name="act" value="upload"><input type="hidden" name="back" value="<?= h($selfHref) ?>"><button class="a-btn a-btn-primary" type="submit"<?= avito_configured() && !$wait ? '' : ' disabled' ?> data-confirm="Запустить загрузку всего каталога на Авито?" title="<?= $wait ? 'Авито разрешает загрузку раз в час. Можно через ' . ceil($wait / 60) . ' мин.' : '' ?>"><?= a_icon('external') ?><span>Загрузить сейчас</span></button></form>
    <?php endif; ?>
  </div></div>
<?= av_tabs('') ?>

<?php if (!avito_configured()): ?>
  <div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span>Чтобы начать, укажите client_id и client_secret во вкладке <a href="/admin/avito/settings">«Настройки»</a>. Список ниже уже показывает, какие товары и по какой цене уйдут на Авито.</span></div>
<?php elseif ($check && $check['error']): ?>
  <div class="a-flash a-flash-err" role="alert"><?= a_icon('alert') ?><span><?= h($check['error']) ?> <a href="/admin/avito/settings#av-connect">Проверить снова</a></span></div>
<?php elseif (!setting_raw('avito_profile')): ?>
  <div class="a-flash a-flash-warn" role="status"><?= a_icon('info') ?><span>Файл сайта ещё не подключён к профилю автозагрузки. <a href="/admin/avito/settings#av-profile">Подключить</a></span></div>
<?php endif; ?>
<?php if ($wait): ?><p class="a-muted av-wait">Следующую загрузку вручную можно запустить через <?= ceil($wait / 60) ?> мин — Авито разрешает не чаще раза в час.</p><?php endif; ?>

<div class="a-stats av-stats">
  <a class="a-stat<?= $f['st'] === 'feed' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'feed', 'page' => null])) ?>"><small>В файле для Авито</small><b><?= $counts['feed'] ?></b><span><?= $s['mode'] === 'test' ? 'пробная партия' : 'весь каталог' ?> · готово <?= $counts['ready'] ?> из <?= $pubN ?></span></a>
  <a class="a-stat<?= $f['st'] === 'active' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'active', 'page' => null])) ?>"><small>Опубликовано</small><b><?= $counts['active'] ?></b><span><?= $sync ? 'на ' . h(av_when($sync['at'])) : 'статусы ещё не получали' ?></span></a>
  <a class="a-stat<?= $f['st'] === 'review' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'review', 'page' => null])) ?>"><small>На проверке</small><b><?= $counts['review'] + $counts['wait'] ?></b><span>ждут Авито</span></a>
  <a class="a-stat<?= $f['st'] === 'rejected' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'rejected', 'page' => null])) ?>"><small>Отклонено</small><b><?= $counts['rejected'] ?></b><span>с причиной</span></a>
  <a class="a-stat<?= $f['st'] === 'off' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'off', 'page' => null])) ?>"><small>Снято</small><b><?= $counts['off'] ?></b><span>убраны с Авито</span></a>
  <a class="a-stat<?= $f['st'] === 'problem' ? ' is-hot' : '' ?>" href="<?= h($href(['st' => 'problem', 'page' => null])) ?>"><small>Не готово</small><b><?= $counts['problem'] ?></b><span>нет цены WB, бренда или раздела</span></a>
</div>

<form class="a-filters av-filters" method="get" action="/admin/avito">
  <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Артикул, номер или название"></label>
  <select name="st" aria-label="Статус"><?php foreach (['' => 'Все на сайте', 'feed' => 'В файле для Авито', 'ready' => 'Готовы к выгрузке', 'test' => 'Пробная партия', 'active' => 'Опубликовано', 'review' => 'На проверке', 'wait' => 'Ждут загрузки', 'rejected' => 'Отклонено', 'off' => 'Снято', 'problem' => 'Не готово', 'out' => 'Не выгружаются', 'excluded' => 'Отмечены «Не выгружать»', 'nowb' => 'Без цены WB', 'own' => 'Своя скидка или цена'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['st'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <select name="cat" aria-label="Категория"><option value="">Все категории</option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $f['cat'] === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
  <select name="sort" aria-label="Порядок"><?php foreach (['' => 'Как в каталоге', 'name' => 'По названию', 'price_desc' => 'Цена: дороже', 'price_asc' => 'Цена: дешевле', 'updated' => 'Недавно обновлённые'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <button class="a-btn a-btn-soft" type="submit">Показать</button>
  <?php if ($query): ?><a class="a-btn a-btn-ghost" href="/admin/avito">Сбросить</a><?php endif; ?>
</form>

<form id="av-bulk" class="av-bulk a-card" method="post" action="/admin/avito/act" data-avito-bulk>
  <?= csrf_field() ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="back" value="<?= h($selfHref) ?>">
  <input type="hidden" name="filter_ids" value="<?= h(implode(',', array_keys($rows))) ?>">
  <div class="av-bulk-sel">
    <label class="av-chk"><input type="checkbox" data-avito-all> Выбрать на странице</label>
    <label class="av-chk"><input type="radio" name="scope" value="selected" checked> Отмеченные <output data-avito-count>0</output></label>
    <label class="av-chk"><input type="radio" name="scope" value="filter"> Все по фильтру (<?= $total ?>)</label>
  </div>
  <div class="av-bulk-acts">
    <div class="av-bulk-disc"><label for="av-bulk-discount">Скидка, %</label><div class="discount-step"><input id="av-bulk-discount" name="discount" type="number" min="0" max="90" step="any" inputmode="decimal" data-percent-step><div class="discount-step-buttons"><button type="button" data-discount-step="-1" aria-label="Уменьшить скидку">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку">+</button></div></div></div>
    <button class="a-btn a-btn-tone a-tone-mint" name="op" value="discount">Применить скидку</button>
    <button class="a-btn a-btn-ghost" name="op" value="discount_reset" formnovalidate>Снять свою скидку</button>
    <button class="a-btn a-btn-ghost" name="op" value="price_reset" formnovalidate>Снять свою цену</button>
    <button class="a-btn a-btn-tone a-tone-sky" name="op" value="test_add" formnovalidate>В пробную партию</button>
    <button class="a-btn a-btn-ghost" name="op" value="test_remove" formnovalidate>Из пробной партии</button>
    <button class="a-btn a-btn-tone a-tone-violet" name="op" value="include" formnovalidate>Выгружать</button>
    <button class="a-btn a-btn-tone a-tone-danger" name="op" value="exclude" formnovalidate data-confirm="Отметить «Не выгружать на Авито»? Опубликованные объявления снимутся при следующей загрузке.">Не выгружать</button>
  </div>
</form>

<p class="a-muted av-count"><?= $total ?> <?= plural($total, 'товар', 'товара', 'товаров') ?><?= $pages > 1 ? ' · страница ' . $page . ' из ' . $pages : '' ?><?php if ($feedMeta): ?> · файл собран <?= h(av_when($feedMeta['at'])) ?> · <a href="/admin/avito/feed" target="_blank" rel="noopener">открыть файл</a><?php endif; ?></p>
<?php if (!$pageRows): ?>
  <div class="a-card a-empty"><p><?= $query ? 'Ничего не нашли.' : 'Каталог пуст.' ?></p></div>
<?php else: ?>
<ul class="av-list" data-avito-rows data-rounding="<?= (int)$s['rounding'] ?>" data-discount="<?= h($s['discount']) ?>">
  <?php foreach ($pageRows as $row) echo av_row($row, $cats, $selfHref); ?>
</ul>
<?php endif; ?>
<?php if ($pages > 1): ?><nav class="av-pages" aria-label="Страницы"><?php for ($i = 1; $i <= $pages; $i++): if ($i > 2 && $i < $pages - 1 && abs($i - $page) > 2) { if ($i === 3 || $i === $pages - 2) echo '<span>…</span>'; continue; } ?><a href="<?= h($href(['page' => $i > 1 ? $i : null])) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a><?php endfor; ?></nav><?php endif; ?>
<?php a_foot();
