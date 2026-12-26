<?php
/** Настройки, сотрудники, профиль, резервные копии, история правок, инструкция */
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sec = $a[0];
$u = admin_user();

/* ================= настройки ================= */
if ($sec === 'settings') {
  $s = site();
  $fields = a_settings_fields();
  if (a_require_post()) {
    if (!is_owner() && ($_POST['action'] ?? '') !== 'save') not_found();
    if (($_POST['action'] ?? '') === 'mail_save' && is_owner()) {
      $m = setting_raw('mail') ?: [];
      $user = strtolower(trim((string)($_POST['mail_user'] ?? '')));
      if ($user !== '' && !filter_var($user, FILTER_VALIDATE_EMAIL)) { flash('Проверьте адрес ящика: например, info@avto-m.pro.', 'err'); redirect('/admin/settings#mail'); }
      $m['user'] = $user; $m['from'] = $user;
      $m['host'] = trim((string)($_POST['mail_host'] ?? '')) ?: 'mail.hosting.reg.ru';
      $m['port'] = in_array((int)($_POST['mail_port'] ?? 0), [465, 587], true) ? (int)$_POST['mail_port'] : 0;
      $m['name'] = trim((string)($_POST['mail_name'] ?? '')) ?: 'Сайт AVTO-M';
      $pw = (string)($_POST['mail_pass'] ?? '');
      if ($pw !== '') $m['pass'] = mail_secret_enc($pw);
      if ($user === '') $m = [];
      setting_save('mail', $m);
      flash($user === '' ? 'Почта на домене выключена: письма уходят через хостинг.' : 'Почта сохранена. Нажмите «Проверить почту» — придёт тестовое письмо.');
      redirect('/admin/settings#mail');
    }
    if (is_owner() && ($_POST['action'] ?? '') === 'test_mail') {
      $e = mail_send(site('notify_emails'), 'Проверка почты сайта AVTO-M', '<p>Если вы читаете это письмо, уведомления о заявках настроены правильно.</p><p>' . h(ru_date(now())) . '</p>');
      flash($e ? 'Письмо не ушло: ' . h($e) . '. Проверьте «Почта на домене» ниже.' : 'Сервер принял тестовое письмо для ' . h(site('notify_emails')) . '. Проверьте входящие и папку «Спам».', $e ? 'err' : 'ok');
      redirect('/admin/settings');
    }
    $new = setting_raw('site') ?: [];
    foreach ($fields as $group) foreach ($group as $f) $new[$f[0]] = trim((string)($_POST[$f[0]] ?? ''));
    $new['metrika_id'] = preg_replace('~\D~', '', $new['metrika_id']);
    $new['bodies'] = array_values(array_filter(array_map('trim', preg_split("~\r?\n|,~", (string)($_POST['bodies'] ?? ''))), 'strlen'));
    $errs = [];
    if (is_owner() && $new['gtm_id']!=='' && !preg_match('~^GTM-[A-Z0-9]{4,16}$~D',$new['gtm_id'])) $errs[]='Проверьте идентификатор Google Tag Manager.';
    if (!phone_norm($new['phone'])) $errs[] = 'Проверьте телефон.';
    if (is_owner()) foreach (preg_split('~[,;\s]+~', $new['notify_emails'], -1, PREG_SPLIT_NO_EMPTY) as $em) if (!filter_var($em, FILTER_VALIDATE_EMAIL)) $errs[] = 'Проверьте адрес ' . h($em) . '.';
    if ($new['email'] && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) $errs[] = 'Проверьте почту на сайте.';
    if ($errs) { flash(implode(' ', $errs), 'err'); }
    else {
      setting_save('site', $new);
      setting_save('analytics_configured',true);
      version_add('site', 'site', $new, 'publish', 'Настройки сохранены');
      flash('Настройки сохранены и уже на сайте.');
    }
    redirect('/admin/settings');
  }
  a_head('Настройки', '/settings');
  ?>
  <form method="post" data-dirty-guard><?= csrf_field() ?>
    <div class="a-page-head"><div><h1>Настройки</h1><p class="a-muted">Контакты, реквизиты и аналитика. Изменения сразу появятся на сайте.</p></div><div class="a-head-btns"><?php if (is_owner()): ?><button class="a-btn a-btn-ghost" type="submit" name="action" value="test_mail" formnovalidate><?= a_icon('mail') ?><span>Проверить почту</span></button><?php endif; ?><button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить</button></div></div>
    <?php foreach ($fields as $title => $group): ?>
      <section class="a-card"><h2><?= h($title) ?></h2><div class="a-row2">
        <?php foreach ($group as $f): ?><?= a_field($f[0], $f[1], $s[$f[0]] ?? '', ['hint' => isset($f[2]) ? h($f[2]) : '']) ?><?php endforeach; ?>
      </div></section>
    <?php endforeach; ?>
    <section class="a-card"><h2>Кузова для подбора</h2><?= a_field('bodies', 'Список', implode("\n", $s['bodies']), ['type' => 'textarea', 'rows' => 5, 'hint' => 'По одному на строку. Порядок — как в выпадающем списке.']) ?></section>
    <div class="a-bar"><button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить</button></div>
  </form>
  <?php if (is_owner()): $mc = mail_conf(); $mm = setting_raw('mail') ?: []; ?>
  <form method="post" class="a-card" id="mail"><?= csrf_field() ?>
    <h2>Почта на домене</h2>
    <p class="a-muted">С этого ящика сайт отправляет заявки. Создайте ящик в панели рег.ру («Почта» → ящик, например <b>info@avto-m.pro</b>) и впишите его адрес и пароль. Сервер рег.ру подставится сам.</p>
    <p class="a-mail-st a-mail-<?= $mc['host'] ? 'on' : 'off' ?>"><?= a_icon($mc['host'] ? 'check-circle' : 'alert') ?><span><?= $mc['host'] ? 'Настроена отправка через ' . h($mc['user'] ?: $mc['host']) . ($mc['src'] === 'config' ? ' (задано в app/config.php — оно главнее этих полей)' : '') : 'Не настроено: письма уходят через хостинг и могут попадать в «Спам»' ?></span></p>
    <div class="a-row2">
      <?= a_field('mail_user', 'Адрес ящика', $mm['user'] ?? '', ['hint' => 'Например, info@avto-m.pro. Пусто — выключить', 'attrs' => ' type="email" autocomplete="off"']) ?>
      <?= a_field('mail_pass', 'Пароль ящика', '', ['type' => 'password', 'hint' => !empty($mm['pass']) ? 'Сохранён. Оставьте пустым, чтобы не менять' : 'Пароль от этого ящика', 'attrs' => ' autocomplete="new-password"']) ?>
      <?= a_field('mail_name', 'Имя отправителя', $mm['name'] ?? 'Сайт AVTO-M') ?>
      <?= a_field('mail_host', 'Почтовый сервер', $mm['host'] ?? 'mail.hosting.reg.ru', ['hint' => 'Для почты рег.ру — mail.hosting.reg.ru, менять не нужно']) ?>
    </div>
    <div class="a-help-btns" style="margin-top:14px"><button class="a-btn a-btn-primary" type="submit" name="action" value="mail_save">Сохранить почту</button><button class="a-btn a-btn-ghost" type="submit" name="action" value="test_mail" formnovalidate><?= a_icon('mail') ?><span>Проверить почту</span></button></div>
  </form>
  <?php endif;
  a_foot(); return;
}

if ($sec === 'account' || $sec === 'users') {
  require __DIR__ . '/users.php';
  return;
}

/* ================= резервные копии ================= */
if ($sec === 'backups') {
  if (($a[1] ?? '') === 'download') {
    $f = basename((string)($_GET['f'] ?? ''));
    $path = backups_dir() . '/' . $f;
    if (!preg_match('~^avtom-[\d-]+(-db)?\.zip$~', $f) || !is_file($path)) redirect('/admin/backups');
    while (ob_get_level()) ob_end_clean(); header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="' . $f . '"'); header('Content-Length: ' . filesize($path)); readfile($path); exit;
  }
  if (a_require_post() && ($_POST['action'] ?? '') === 'restore') {
    if (!is_owner()) { flash('Восстанавливать копию может только владелец.', 'err'); redirect('/admin/backups'); }
    $up = $_FILES['zip'] ?? null;
    if (!$up || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
      flash(($up['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($up['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE ? 'Архив больше, чем разрешает хостинг (' . h(ini_get('upload_max_filesize')) . '). Скачайте копию «Только база» или увеличьте лимит в панели хостинга.' : 'Выберите файл копии (.zip).', 'err');
      redirect('/admin/backups');
    }
    try { $msg = backup_restore($up['tmp_name']); } catch (Throwable $e) { flash('Не получилось: ' . h($e->getMessage()), 'err'); redirect('/admin/backups'); }
    admin_logout(); // сотрудники и пароли — из копии, входим заново; итог покажется после входа
    redirect('/admin/login?restored=1');
  }
  if (a_require_post()) {
    try { $n = backup_create(($_POST['what'] ?? '') !== 'db'); flash('Копия создана: ' . h($n)); } catch (Throwable $e) { flash('Не получилось: ' . h($e->getMessage()), 'err'); }
    redirect('/admin/backups');
  }
  a_head('Резервные копии', '/backups');
  $list = backups_list();
  ?>
  <div class="a-page-head"><div><h1>Резервные копии</h1><p class="a-muted">Копия базы и фото создаётся сама раз в сутки, хранятся последние <?= (int)cfg('backup_keep', 14) ?>. Скачивайте копию себе раз в неделю.</p></div>
    <form class="a-head-btns" method="post"><?= csrf_field() ?><button class="a-btn a-btn-ghost" name="what" value="db">Только база</button><button class="a-btn a-btn-primary" name="what" value="all"><?= a_icon('plus') ?>Создать копию сейчас</button></form></div>
  <div class="a-card a-card-flush"><?php if (!$list): ?><p class="a-pad a-muted">Копий пока нет.</p><?php endif; ?><ul class="a-plist"><?php foreach ($list as $b): ?><li class="a-prow"><span class="a-prow-img"><?= a_icon('lock') ?></span><span class="a-prow-main"><b><?= h(date('d.m.Y H:i', $b['time'])) ?></b><small><?= h($b['name']) ?> · <?= number_format($b['size'] / 1048576, 1, ',', ' ') ?> МБ</small></span><a class="a-btn a-btn-soft a-btn-sm" href="/admin/backups/download?f=<?= h(rawurlencode($b['name'])) ?>">Скачать</a></li><?php endforeach; ?></ul></div>
  <div class="a-card"><h2>Восстановить из копии</h2>
    <p class="a-mini">Выберите архив, который вы скачали в этом разделе. Вернутся товары, заявки, тексты, обложки, сотрудники и их пароли — как в день копии. Текущее состояние перед этим сохранится отдельной копией.</p>
    <?php if (is_owner()): ?><form method="post" enctype="multipart/form-data" class="a-restore" onsubmit="return confirm('Заменить данные сайта данными из копии? Текущее состояние сохранится отдельной копией.')"><?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="file" name="zip" accept=".zip,application/zip" required> <button class="a-btn a-btn-primary" type="submit">Восстановить</button></form>
    <p class="a-hint">Хостинг принимает файлы до <?= h(ini_get('upload_max_filesize')) ?>. Большой архив с фото не проходит — восстановите копию «Только база».</p>
    <?php else: ?><p class="a-hint">Доступно владельцу.</p><?php endif; ?>
    <p class="a-hint">Данные сайта хранятся вне папки сайта, поэтому перезаливка архива их не стирает.</p></div>
  <?php
  a_foot(); return;
}

/* ================= история правок ================= */
if ($sec === 'history') {
  $names = ['user' => 'Сотрудник', 'product' => 'Товар', 'content' => 'Страница', 'category' => 'Категория', 'brand' => 'Марка', 'site' => 'Настройки', 'cars' => 'Автомобили', 'attributes' => 'Характеристики', 'site_image' => 'Картинка сайта'];
  $rows = q_all('SELECT v.id, v.entity, v.entity_id, v.action, v.user_name, v.note, v.created_at, p.name AS pname FROM versions v LEFT JOIN products p ON v.entity = \'product\' AND p.id = CAST(v.entity_id AS INTEGER) ORDER BY v.id DESC LIMIT 200');
  $ck = content_keys();
  if (a_require_post() && ($_POST['action'] ?? '') === 'restore_product') {
    if (!admin_can('products')) not_found();
    $v = q_one("SELECT * FROM versions WHERE id = ? AND entity = 'product' AND action = 'delete'", [(int)$_POST['id']]);
    if ($v) {
      $d = json_decode($v['data'], true);
      $sku = $d['sku']; if (q_val('SELECT id FROM products WHERE sku = ?', [$sku])) $sku .= '-восст';
      $slug = $d['slug']; if (q_val('SELECT id FROM products WHERE slug = ?', [$slug])) $slug .= '-' . time();
      $nid = q_ins('products', ['slug' => $slug, 'sku' => $sku, 'sku_norm' => norm_code($sku), 'name' => $d['name'], 'category_id' => q_val('SELECT id FROM categories WHERE id = ?', [$d['category_id']]) ?: null, 'published' => 0, 'created_at' => now(), 'updated_at' => now()]);
      $d['sku'] = $sku; $d['slug'] = $slug; $d['published'] = 0;
      draft_save('product', $nid, $d);
      flash('Товар восстановлен как черновик — проверьте и опубликуйте.'); redirect('/admin/products/' . $nid);
    }
  }
  a_head('История правок', '/history');
  ?>
  <div class="a-page-head"><div><h1>История правок</h1><p class="a-muted">Кто, что и когда опубликовал. Последние 200 записей.</p></div></div>
  <div class="a-card a-card-flush"><ul class="a-timeline">
    <?php foreach ($rows as $r):
      $what = $names[$r['entity']] ?? $r['entity'];
      $label = $r['entity'] === 'product' ? ($r['pname'] ?: json_decode(q_val('SELECT data FROM versions WHERE id = ?', [$r['id']]), true)['name'] ?? '') : ($r['entity'] === 'content' ? ($ck[$r['entity_id']] ?? $r['entity_id']) : '');
      $link = $r['entity'] === 'product' && $r['pname'] ? '/admin/products/' . (int)$r['entity_id'] : ($r['entity'] === 'content' ? '/admin/pages/' . $r['entity_id'] : null); if ($r['entity'] === 'site_image') { $label = site_image_slot($r['entity_id'])[0] ?? $r['entity_id']; $link = '/admin/images'; }
      if ($link && !admin_route_allowed(substr($link, 6))) $link = null; ?>
      <li><div><b><?= h($what) ?><?= $label ? ' «' . ($link ? '<a href="' . h($link) . '">' . h($label) . '</a>' : h($label)) . '»' : '' ?> — <?= h(mb_strtolower($r['note'] ?: $r['action'])) ?></b><small><?= h(ru_date($r['created_at'])) ?> · <?= h($r['user_name']) ?></small></div>
        <?php if (admin_can('products') && $r['entity'] === 'product' && $r['action'] === 'delete'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="restore_product"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="a-btn a-btn-soft a-btn-sm">Восстановить</button></form><?php endif; ?></li>
    <?php endforeach; ?>
  </ul></div>
  <?php
  a_foot(); return;
}

/* ================= инструкция ================= */
if ($sec === 'help') {
  a_head('Инструкция', '/help');
  echo '<div class="a-page-head"><div><h1>Инструкция</h1><p class="a-muted">Нажмите на раздел — он раскроется. «Открыть раздел» ведёт прямо в него.</p></div><div class="a-head-btns"><a class="a-btn a-btn-soft" href="/admin?tour=1">Пройти обучение заново</a></div></div>';
  echo '<div class="a-guide">';
  foreach (a_guide() as $i => $g) {
    $id = 'g-' . (trim((string)$g['route'], '/') ?: ($g['route'] === '' ? 'home' : 'x' . $i));
    $open = ($g['route'] !== null && $g['route'] !== '' && $g['route'][0] === '/' && !in_array($g['route'], ['/start', '/trouble'], true)) ? '<a class="a-btn a-btn-soft a-btn-sm" href="/admin' . h($g['route']) . '">Открыть раздел' . a_icon('chevron-r') . '</a>' : ($g['route'] === '' ? '<a class="a-btn a-btn-soft a-btn-sm" href="/admin">Открыть раздел' . a_icon('chevron-r') . '</a>' : '');
    echo '<details class="a-card a-guide-i" id="' . h($id) . '"' . ($i === 0 ? ' open' : '') . '><summary><span class="a-guide-n">' . ($i + 1) . '</span><b>' . h($g['title']) . '</b>' . a_icon('chevron-r') . '</summary><div class="a-prose">' . md($g['md']) . '</div>' . ($open ? '<div class="a-guide-go">' . $open . '</div>' : '') . '</details>';
  }
  echo '</div>';
  echo '<script>(function(){var h=location.hash&&document.getElementById(location.hash.slice(1));if(h&&h.tagName==="DETAILS"){h.open=true;h.scrollIntoView({block:"start"});}})();</script>';
  a_foot(); return;
}
