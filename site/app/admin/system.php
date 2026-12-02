<?php
/** Настройки, сотрудники, профиль, резервные копии, история правок, инструкция */
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sec = $a[0];
$u = admin_user();

/* ================= настройки ================= */
if ($sec === 'settings') {
  $s = site();
  $fields = [
    'Тексты шапки и подвала' => [['tagline', 'Девиз', 'Качество по доступной цене'], ['header_note', 'Подпись рядом с логотипом в шапке'], ['footer_text', 'Текст под логотипом в подвале']],
    'Контакты на сайте' => [['phone', 'Телефон'], ['email', 'Почта на сайте'], ['hours', 'Часы работы — полностью', 'Ежедневно с 9:00 до 18:00'], ['hours_short', 'Часы работы — коротко', 'Пн–Вс 9:00–18:00'], ['hours_open', 'Открываемся (для поисковиков)', '09:00'], ['hours_close', 'Закрываемся', '18:00']],
    'Адрес' => [['address', 'Адрес полностью'], ['address_short', 'Адрес коротко (в шапке)'], ['region', 'Регион'], ['city', 'Город'], ['street', 'Улица и дом'], ['map_query', 'Адрес для Яндекс Карт', 'Как найти точку в поиске Яндекс Карт']],
    'Реквизиты и документы' => [['org_name', 'Продавец полностью'], ['org_short', 'Коротко'], ['inn', 'ИНН'], ['ogrnip', 'ОГРНИП'], ['legal_address', 'Адрес для документов', 'Пусто — берётся адрес выше'], ['privacy_email', 'Почта для вопросов о персональных данных', 'Пусто — почта на сайте'], ['consent_version', 'Дата редакции документов', 'Меняйте, когда правите политику: дата попадёт в документы и в согласия заявок']],
    'Заявки и аналитика' => [['notify_emails', 'Куда присылать заявки', 'Можно несколько адресов через запятую'], ['metrika_id', 'Номер счётчика Яндекс Метрики', 'Только цифры. Счётчик включается после согласия посетителя на cookie'], ['yandex_verification', 'Код подтверждения Яндекс Вебмастера', 'Из мета-тега yandex-verification, только значение content']],
    'Ссылки' => [['delivery_url', 'Страница «Условия доставки»', 'Куда ведёт ссылка «Условия доставки» в карточке товара. Пусто — раздел «Доставка» на странице «Как купить»'], ['wb_store_url', 'Магазин на Wildberries', 'Необязательно'], ['ozon_store_url', 'Магазин на Ozon', 'Необязательно'], ['vk_url', 'ВКонтакте', 'Необязательно'], ['tg_url', 'Телеграм-канал', 'Необязательно'], ['max_url', 'MAX', 'Необязательно'], ['mp_tags', 'Метки переходов на Wildberries и Ozon', 'Например: utm_source=avto-m.pro&utm_medium=referral&utm_campaign=site. Добавляются к ссылке, если в ней нет своих меток. По ним в кабинетах WB и Ozon видно продажи с сайта. Пусто — без меток']],
  ];
  if (a_require_post()) {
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
    if (($_POST['action'] ?? '') === 'test_mail') {
      $e = mail_send(site('notify_emails'), 'Проверка почты сайта AVTO-M', '<p>Если вы читаете это письмо, уведомления о заявках настроены правильно.</p><p>' . h(ru_date(now())) . '</p>');
      flash($e ? 'Письмо не ушло: ' . h($e) . '. Проверьте «Почта на домене» ниже.' : 'Тестовое письмо отправлено на ' . h(site('notify_emails')) . ' — проверьте входящие (и «Спам»).', $e ? 'err' : 'ok');
      redirect('/admin/settings');
    }
    $new = setting_raw('site') ?: [];
    foreach ($fields as $group) foreach ($group as $f) $new[$f[0]] = trim((string)($_POST[$f[0]] ?? ''));
    $new['metrika_id'] = preg_replace('~\D~', '', $new['metrika_id']);
    $new['bodies'] = array_values(array_filter(array_map('trim', preg_split("~\r?\n|,~", (string)($_POST['bodies'] ?? ''))), 'strlen'));
    $errs = [];
    if (!phone_norm($new['phone'])) $errs[] = 'Проверьте телефон.';
    foreach (preg_split('~[,;\s]+~', $new['notify_emails'], -1, PREG_SPLIT_NO_EMPTY) as $em) if (!filter_var($em, FILTER_VALIDATE_EMAIL)) $errs[] = 'Проверьте адрес ' . h($em) . '.';
    if ($new['email'] && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) $errs[] = 'Проверьте почту на сайте.';
    if ($errs) { flash(implode(' ', $errs), 'err'); }
    else { setting_save('site', $new); version_add('site', 'site', $new, 'publish', 'Настройки сохранены'); flash('Настройки сохранены и уже на сайте.'); }
    redirect('/admin/settings');
  }
  a_head('Настройки', '/settings');
  ?>
  <form method="post" data-dirty-guard><?= csrf_field() ?>
    <div class="a-page-head"><div><h1>Настройки</h1><p class="a-muted">Контакты, реквизиты, почта для заявок и аналитика. Сохраняются сразу.</p></div><div class="a-head-btns"><button class="a-btn a-btn-ghost" type="submit" name="action" value="test_mail" formnovalidate><?= a_icon('mail') ?><span>Проверить почту</span></button><button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить</button></div></div>
    <?php foreach ($fields as $title => $group): ?>
      <section class="a-card"><h2><?= h($title) ?></h2><div class="a-row2">
        <?php foreach ($group as $f): ?><?= a_field($f[0], $f[1], $s[$f[0]] ?? '', ['hint' => isset($f[2]) ? h($f[2]) : '']) ?><?php endforeach; ?>
      </div></section>
    <?php endforeach; ?>
    <section class="a-card"><h2>Кузова для подбора</h2><?= a_field('bodies', 'Список', implode("\n", $s['bodies']), ['type' => 'textarea', 'rows' => 5, 'hint' => 'По одному на строку. Порядок — как в выпадающем списке.']) ?></section>
    <div class="a-bar"><button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить</button></div>
  </form>
  <?php $mc = mail_conf(); $mm = setting_raw('mail') ?: []; ?>
  <form method="post" class="a-card" id="mail"><?= csrf_field() ?>
    <h2>Почта на домене</h2>
    <p class="a-muted">С этого ящика сайт отправляет заявки. Создайте ящик в панели рег.ру («Почта» → ящик, например <b>info@avto-m.pro</b>) и впишите его адрес и пароль. Сервер рег.ру подставится сам.</p>
    <p class="a-mail-st a-mail-<?= $mc['host'] ? 'on' : 'off' ?>"><?= a_icon($mc['host'] ? 'check-circle' : 'alert') ?><span><?= $mc['host'] ? 'Работает через ' . h($mc['user'] ?: $mc['host']) . ($mc['src'] === 'config' ? ' (задано в app/config.php — оно главнее этих полей)' : '') : 'Не настроено: письма уходят через хостинг и могут попадать в «Спам»' ?></span></p>
    <?php if (is_owner()): ?>
    <div class="a-row2">
      <?= a_field('mail_user', 'Адрес ящика', $mm['user'] ?? '', ['hint' => 'Например, info@avto-m.pro. Пусто — выключить', 'attrs' => ' type="email" autocomplete="off"']) ?>
      <?= a_field('mail_pass', 'Пароль ящика', '', ['type' => 'password', 'hint' => !empty($mm['pass']) ? 'Сохранён. Оставьте пустым, чтобы не менять' : 'Пароль от этого ящика', 'attrs' => ' autocomplete="new-password"']) ?>
      <?= a_field('mail_name', 'Имя отправителя', $mm['name'] ?? 'Сайт AVTO-M') ?>
      <?= a_field('mail_host', 'Почтовый сервер', $mm['host'] ?? 'mail.hosting.reg.ru', ['hint' => 'Для почты рег.ру — mail.hosting.reg.ru, менять не нужно']) ?>
    </div>
    <div class="a-help-btns" style="margin-top:14px"><button class="a-btn a-btn-primary" type="submit" name="action" value="mail_save">Сохранить почту</button><button class="a-btn a-btn-ghost" type="submit" name="action" value="test_mail" formnovalidate><?= a_icon('mail') ?><span>Проверить почту</span></button></div>
    <?php else: ?><p class="a-muted">Менять почту может владелец.</p><?php endif; ?>
  </form>
  <?php
  a_foot(); return;
}

/* ================= профиль ================= */
if ($sec === 'account') {
  if (a_require_post()) {
    $p = (string)($_POST['password'] ?? '');
    if (!password_verify((string)($_POST['current'] ?? ''), $u['pass_hash'])) flash('Текущий пароль неверный.', 'err');
    elseif ($e = password_problem($p)) flash($e, 'err');
    elseif ($p !== ($_POST['password2'] ?? '')) flash('Пароли не совпадают.', 'err');
    else { $h = password_hash($p, PASSWORD_DEFAULT); q('UPDATE users SET pass_hash = ?, name = ? WHERE id = ?', [$h, trim($_POST['name'] ?? $u['name']) ?: $u['name'], $u['id']]); $_SESSION['ph'] = substr($h, -12); flash('Пароль изменён. На других устройствах нужно войти заново.'); }
    redirect('/admin/account');
  }
  a_head('Профиль', '/account');
  ?>
  <div class="a-page-head"><div><h1>Профиль</h1><p class="a-muted">Логин: <?= h($u['login']) ?> · <?= $u['role'] === 'owner' ? 'владелец' : 'менеджер' ?></p></div></div>
  <form class="a-card a-narrow" method="post"><?= csrf_field() ?>
    <?= a_field('name', 'Имя', $u['name']) ?>
    <?= a_field('current', 'Текущий пароль', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="current-password"']) ?>
    <div class="a-row2"><?= a_field('password', 'Новый пароль — от 10 символов', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="new-password"']) ?><?= a_field('password2', 'Ещё раз', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="new-password"']) ?></div>
    <button class="a-btn a-btn-primary" type="submit">Сменить пароль</button>
  </form>
  <?php
  a_foot(); return;
}

/* ================= менеджеры (сотрудники) =================
   Владелец добавляет менеджеров: имя, логин, роль, пароль (свой или придуманный нами — показывается один раз).
   Менеджер работает с товарами, страницами, картинками, заявками и настройками сайта; владелец — ещё с сотрудниками,
   почтой и удалением заявок. Последнего владельца нельзя отключить, удалить или сделать менеджером. */
if ($sec === 'users') {
  if (!is_owner()) { flash('Раздел доступен только владельцу.', 'err'); redirect('/admin'); }
  $ROLES = ['manager' => 'Менеджер', 'owner' => 'Владелец'];
  $owners = function ($except = 0) { return (int)q_val("SELECT COUNT(*) FROM users WHERE role = 'owner' AND active = 1 AND id <> ?", [$except]); };
  $genpw = function () { return substr(strtr(base64_encode(random_bytes(12)), '+/=', 'xyz'), 0, 14); };
  if (a_require_post()) {
    $act = $_POST['action'] ?? '';
    $role = ($_POST['role'] ?? '') === 'owner' ? 'owner' : 'manager';
    if ($act === 'add') {
      $login = trim($_POST['login'] ?? ''); $name = trim($_POST['name'] ?? ''); $pw = (string)($_POST['password'] ?? '');
      if ($login === '' || $name === '') flash('Укажите имя и логин.', 'err');
      elseif (!preg_match('~^[\p{L}\p{N}._@-]{3,40}$~u', $login)) flash('Логин — от 3 до 40 букв и цифр, без пробелов.', 'err');
      elseif (q_val('SELECT id FROM users WHERE login = ?', [$login])) flash('Такой логин уже есть.', 'err');
      elseif ($pw !== '' && ($e = password_problem($pw))) flash(h($e), 'err');
      else {
        $own = $pw !== ''; if (!$own) $pw = $genpw();
        q_ins('users', ['login' => $login, 'name' => $name, 'pass_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => $role, 'active' => 1, 'created_at' => now()]);
        if ($own) flash(($role === 'owner' ? 'Владелец' : 'Менеджер') . ' ' . h($name) . ' добавлен. Логин: ' . h($login) . ', пароль — тот, что вы задали.');
        else $_SESSION['shown_pw'] = [$login, $pw];
      }
      redirect('/admin/users');
    }
    $uid = (int)($_POST['id'] ?? 0);
    $x = $uid ? q_one('SELECT * FROM users WHERE id = ?', [$uid]) : null;
    if ($x && $uid !== (int)$u['id']) {
      $lastOwner = $x['role'] === 'owner' && $x['active'] && !$owners($uid);
      if ($act === 'toggle') { if ($lastOwner) flash('Это единственный владелец — его нельзя отключить.', 'err'); else q('UPDATE users SET active = 1 - active WHERE id = ?', [$uid]); }
      if ($act === 'reset') { $pw = $genpw(); q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $uid]); $_SESSION['shown_pw'] = [$x['login'], $pw]; }
      if ($act === 'edit') {
        $name = trim($_POST['name'] ?? '') ?: $x['name'];
        if ($lastOwner && $role !== 'owner') flash('Это единственный владелец — роль не изменена.', 'err');
        else { q('UPDATE users SET name = ?, role = ? WHERE id = ?', [$name, $role, $uid]); flash('Сохранено: ' . h($name) . ' — ' . mb_strtolower($ROLES[$role]) . '.'); }
      }
      if ($act === 'delete') {
        if ($lastOwner) flash('Это единственный владелец — его нельзя удалить.', 'err');
        else { q('DELETE FROM users WHERE id = ?', [$uid]); flash('Доступ ' . h($x['name']) . ' удалён. Правки в истории остаются с его именем.'); }
      }
    }
    redirect('/admin/users');
  }
  $shown = $_SESSION['shown_pw'] ?? null; unset($_SESSION['shown_pw']);
  a_head('Менеджеры', '/users');
  ?>
  <div class="a-page-head"><div><h1>Менеджеры и сотрудники</h1><p class="a-muted">Менеджер работает с товарами, страницами, картинками, заявками и настройками сайта. Владелец — ещё с сотрудниками, почтой и удалением заявок.</p></div><div class="a-head-btns"><a class="a-btn a-btn-primary" href="#a-add-user"><?= a_icon('plus') ?><span>Добавить менеджера</span></a></div></div>
  <?php if ($shown): ?><div class="a-card a-ok-card"><h2>Пароль для <?= h($shown[0]) ?></h2><p class="a-big-code" data-copy="<?= h($shown[1]) ?>"><?= h($shown[1]) ?></p><p class="a-hint">Показываем один раз. Передайте лично или в защищённом мессенджере — не по почте. При первом входе менеджер увидит обучение по всему интерфейсу и сможет сменить пароль в профиле.</p></div><?php endif; ?>
  <div class="a-card a-card-flush"><ul class="a-plist"><?php foreach (q_all('SELECT * FROM users ORDER BY role = \'owner\' DESC, id') as $x): $me = $x['id'] == $u['id']; ?>
    <li class="a-prow a-urow<?= $x['active'] ? '' : ' is-off' ?>"><span class="a-prow-img a-avatar"><?= h(mb_substr($x['name'], 0, 1)) ?></span><span class="a-prow-main"><b><?= h($x['name']) ?></b><small><?= h($x['login']) ?> · <?= h(mb_strtolower($ROLES[$x['role']] ?? 'Менеджер')) ?><?= $x['active'] ? '' : ' · отключён' ?> · вход: <?= $x['last_login'] ? h(ru_date($x['last_login'])) : 'ещё не входил' ?></small></span>
      <?php if (!$me): ?><details class="a-uedit"><summary class="a-btn a-btn-ghost a-btn-sm">Изменить</summary>
        <form method="post" class="a-uedit-f"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$x['id'] ?>">
          <div class="a-row3"><?= a_field('name', 'Имя', $x['name'], ['attrs' => ' id="f_name_' . (int)$x['id'] . '"']) ?><?= a_field('role', 'Роль', $x['role'], ['type' => 'select', 'options' => $ROLES]) ?></div>
          <div class="a-btns"><button class="a-btn a-btn-primary a-btn-sm" name="action" value="edit">Сохранить</button><button class="a-btn a-btn-ghost a-btn-sm" name="action" value="reset" data-confirm="Выдать новый пароль для <?= h($x['login']) ?>? Старый перестанет работать.">Новый пароль</button><button class="a-btn a-btn-<?= $x['active'] ? 'ghost' : 'soft' ?> a-btn-sm" name="action" value="toggle"><?= $x['active'] ? 'Отключить доступ' : 'Включить доступ' ?></button><button class="a-link-btn a-danger" name="action" value="delete" data-confirm="Удалить доступ <?= h($x['name']) ?>? Войти с этим логином больше нельзя.">Удалить</button></div>
        </form></details>
      <?php else: ?><span class="a-pill a-pill-ok">Это вы</span><?php endif; ?></li>
  <?php endforeach; ?></ul></div>
  <form class="a-card" method="post" id="a-add-user" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="add"><h2>Добавить менеджера</h2>
    <div class="a-row3"><?= a_field('name', 'Имя', '', ['required' => true, 'placeholder' => 'Например, Ольга']) ?><?= a_field('login', 'Логин для входа', '', ['required' => true, 'attrs' => ' autocomplete="off" autocapitalize="off" spellcheck="false"', 'placeholder' => 'olga']) ?><?= a_field('role', 'Роль', 'manager', ['type' => 'select', 'options' => $ROLES]) ?></div>
    <?= a_field('password', 'Пароль', '', ['type' => 'password', 'optional' => true, 'attrs' => ' autocomplete="new-password" minlength="10"', 'hint' => 'От 10 символов. Оставьте пустым — придумаем надёжный и покажем один раз.']) ?>
    <button class="a-btn a-btn-primary" type="submit"><?= a_icon('plus') ?><span>Добавить менеджера</span></button></form>
  <?php
  a_foot(); return;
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
  $names = ['product' => 'Товар', 'content' => 'Страница', 'category' => 'Категория', 'brand' => 'Марка', 'site' => 'Настройки', 'cars' => 'Автомобили', 'attributes' => 'Характеристики', 'site_image' => 'Картинка сайта'];
  $rows = q_all('SELECT v.id, v.entity, v.entity_id, v.action, v.user_name, v.note, v.created_at, p.name AS pname FROM versions v LEFT JOIN products p ON v.entity = \'product\' AND p.id = CAST(v.entity_id AS INTEGER) ORDER BY v.id DESC LIMIT 200');
  $ck = content_keys();
  if (a_require_post() && ($_POST['action'] ?? '') === 'restore_product') {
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
      $link = $r['entity'] === 'product' && $r['pname'] ? '/admin/products/' . (int)$r['entity_id'] : ($r['entity'] === 'content' ? '/admin/pages/' . $r['entity_id'] : null); if ($r['entity'] === 'site_image') { $label = site_image_slot($r['entity_id'])[0] ?? $r['entity_id']; $link = '/admin/images'; } ?>
      <li><div><b><?= h($what) ?><?= $label ? ' «' . ($link ? '<a href="' . h($link) . '">' . h($label) . '</a>' : h($label)) . '»' : '' ?> — <?= h(mb_strtolower($r['note'] ?: $r['action'])) ?></b><small><?= h(ru_date($r['created_at'])) ?> · <?= h($r['user_name']) ?></small></div>
        <?php if ($r['entity'] === 'product' && $r['action'] === 'delete'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="restore_product"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="a-btn a-btn-soft a-btn-sm">Восстановить</button></form><?php endif; ?></li>
    <?php endforeach; ?>
  </ul></div>
  <?php
  a_foot(); return;
}

/* ================= инструкция ================= */
if ($sec === 'help') {
  a_head('Инструкция', '/help');
  echo '<div class="a-page-head"><div><h1>Инструкция</h1><p class="a-muted">Нажмите на раздел — он раскроется. «Открыть раздел» ведёт прямо в него.</p></div><div class="a-head-btns"><a class="a-btn a-btn-soft" href="/admin?tour=1">Пройти обучение заново · ≈5 минут</a></div></div>';
  echo '<div class="a-guide">';
  foreach (a_guide() as $i => $g) {
    $id = 'g-' . (trim((string)$g['route'], '/') ?: ($g['route'] === '' ? 'home' : 'x' . $i));
    $open = ($g['route'] !== null && $g['route'] !== '' && $g['route'][0] === '/' && !in_array($g['route'], ['/start', '/trouble'], true)) ? '<a class="a-btn a-btn-soft a-btn-sm" href="/admin' . h($g['route']) . '">Открыть раздел' . a_icon('chevron-r') . '</a>' : ($g['route'] === '' ? '<a class="a-btn a-btn-soft a-btn-sm" href="/admin">Открыть раздел' . a_icon('chevron-r') . '</a>' : '');
    echo '<details class="a-card a-guide-i" id="' . h($id) . '"' . ($i === 0 ? ' open' : '') . '><summary><span class="a-guide-n">' . ($i + 1) . '</span><b>' . h($g['title']) . '</b>' . a_icon('chevron-r') . '</summary><div class="a-prose">' . md($g['md']) . '</div>' . ($open ? '<div class="a-guide-go">' . $open . '</div>' : '') . '</details>';
  }
  echo '</div>';
  echo '<script>(function(){var h=location.hash&&document.querySelector(location.hash);if(h&&h.tagName==="DETAILS"){h.open=true;h.scrollIntoView({block:"start"});}})();</script>';
  a_foot(); return;
}
