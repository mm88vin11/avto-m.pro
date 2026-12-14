<?php
/** Панель управления AVTO-M. Все адреса /admin/... проходят здесь. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require __DIR__ . '/ui.php';
require __DIR__.'/shops.php';
if (($seg[1]??'')==='shop') {
  if (!ctype_digit($seg[2]??'')) not_found();
  $kind=($seg[3]??'')==='avito'?'avito':(array_slice($seg,3)===['products','mp']?'mp':'');
  if (!$kind || !isset(shop_list($kind)[(int)$seg[2]])) not_found();
  shop_select($kind,(int)$seg[2]);
  array_splice($seg,1,2);
}

if (($seg[1] ?? '') === 'avito') {
  require_once __DIR__.'/avito-progress.php';
  if ($seg === ['admin','avito','progress'] && $method === 'GET') av_progress_read();
}
session_start_admin();
$a = array_slice($seg, 1);
$route = '/' . implode('/', $a);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

/* --- первый запуск: создание владельца --- */
if (!users_exist()) {
  $code = setup_code();
  $err = '';
  if ($isPost && csrf_ok()) {
    $p = (string)($_POST['password'] ?? '');
    if ($code === '') $err = setup_code_error() ?: 'Код настройки не найден.';
    elseif (!hash_equals($code, strtoupper(trim((string)($_POST['code'] ?? ''))))) { usleep(300000); $err = 'Неверный код настройки.'; }
    elseif (trim($_POST['login'] ?? '') === '' || trim($_POST['name'] ?? '') === '') $err = 'Заполните логин и имя.';
    elseif ($e = password_problem($p)) $err = $e;
    elseif ($p !== ($_POST['password2'] ?? '')) $err = 'Пароли не совпадают.';
    else {
      q_ins('users', ['login' => trim($_POST['login']), 'name' => trim($_POST['name']), 'pass_hash' => password_hash($p, PASSWORD_DEFAULT), 'role' => 'owner', 'active' => 1, 'created_at' => now()]);
      setup_code_clear();
      admin_login(trim($_POST['login']), $p);
      flash('Готово! Вы вошли как владелец. Начните с раздела «Настройки» — проверьте контакты.');
      redirect('/admin');
    }
  }
  a_head('Первый запуск');
  ?>
  <form class="a-auth-box" method="post" action="/admin">
    <img class="logo-img" src="<?= h(site_img('logo')) ?>" alt="AVTO-M" width="220" height="68">
    <h1>Первый запуск</h1>
    <p class="a-muted">Создайте учётную запись владельца. Код настройки лежит на хостинге в файле <code>app/data/setup-code.txt</code> — он приходит вместе с архивом сайта.</p>
    <?php if ($code === '' && !$err) $err = setup_code_error(); ?>
    <?php if ($err): ?><div class="a-flash a-flash-err"><?= a_icon('alert') ?><span><?= h($err) ?></span></div><?php endif; ?>
    <?= csrf_field() ?>
    <?= a_field('code', 'Код настройки', '', ['required' => true, 'attrs' => ' autocomplete="off"']) ?>
    <?= a_field('name', 'Ваше имя', $_POST['name'] ?? '', ['required' => true]) ?>
    <?= a_field('login', 'Логин', $_POST['login'] ?? '', ['required' => true, 'attrs' => ' autocomplete="username"']) ?>
    <?= a_field('password', 'Пароль — от 10 символов', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="new-password"']) ?>
    <?= a_field('password2', 'Пароль ещё раз', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="new-password"']) ?>
    <button class="a-btn a-btn-primary a-btn-block" type="submit">Создать и войти</button>
  </form>
  <?php
  a_foot();
  exit;
}

/* --- вход и выход --- */
if ($route === '/logout') { if ($isPost && csrf_ok()) admin_logout(); redirect('/admin/login'); }
if (!admin_user()) {
  $err = '';
  if ($isPost && $route === '/login' && csrf_ok()) {
    $err = admin_login((string)($_POST['login'] ?? ''), (string)($_POST['password'] ?? ''));
    if (!$err) { $to = (string)($_SESSION['after_login'] ?? '/admin'); unset($_SESSION['after_login']); redirect(strpos($to, '/admin') === 0 ? $to : '/admin'); }
  } elseif ($isPost && $route === '/login') {
    $err = empty($_COOKIE[session_name()])
      ? 'Браузер не передал cookie входа. Разрешите cookie для этого сайта и обновите страницу.'
      : 'Сессия входа истекла. Введите пароль ещё раз.';
  } elseif ($route !== '/login') { $_SESSION['after_login'] = $_SERVER['REQUEST_URI']; redirect('/admin/login'); }
  a_head('Вход');
  ?>
  <form class="a-auth-box" method="post" action="/admin/login">
    <img class="logo-img" src="<?= h(site_img('logo')) ?>" alt="AVTO-M" width="220" height="68">
    <h1>Вход в панель управления</h1>
    <?php if ($err): ?><div class="a-flash a-flash-err"><?= a_icon('alert') ?><span><?= h($err) ?></span></div><?php endif; ?>
    <?php if (!$err && isset($_GET['restored'])): ?><div class="a-flash a-flash-ok"><?= a_icon('check-circle') ?><span>Данные восстановлены из копии. Войдите с паролем, который действовал на день копии.</span></div><?php endif; ?>
    <?= csrf_field() ?>
    <?= a_field('login', 'Логин', $_POST['login'] ?? '', ['required' => true, 'attrs' => ' autocomplete="username" autofocus']) ?>
    <?= a_field('password', 'Пароль', '', ['type' => 'password', 'required' => true, 'attrs' => ' autocomplete="current-password"']) ?>
    <button class="a-btn a-btn-primary a-btn-block" type="submit">Войти</button>
    <p class="a-muted a-center">Забыли пароль — попросите владельца сбросить его в разделе «Менеджеры».</p>
  </form>
  <?php
  a_foot();
  exit;
}

/* --- разделы --- */

$r0 = $a[0] ?? '';
switch ($r0) {
  case 'new-shop':
    if(!is_owner() || !a_require_post()) not_found();
    $kind=(string)($_POST['kind']??'');
    try {
      $id=shop_create($kind,(string)($_POST['shop_name']??''));
      redirect('/admin/shop/'.$id.($kind==='avito'?'/avito/settings':'/products/mp'));
    } catch (DomainException $e) { flash($e->getMessage(),'err'); redirect($kind==='avito'?'/admin/avito':'/admin/products/mp'); }
    break;
  case '': case 'login': require __DIR__ . '/dashboard.php'; break;
  case 'notifications': require __DIR__.'/notifications.php'; break;
  case 'products': require __DIR__ . '/products.php'; break;
  case 'avito': av_progress_begin(); require __DIR__ . '/avito.php'; break;
  case 'upload': require __DIR__ . '/upload.php'; break;
  case 'images': require __DIR__ . '/images.php'; break;
  case 'categories': case 'brands': case 'cars': case 'attributes': require __DIR__ . '/refs.php'; break;
  case 'pages': require __DIR__ . '/pages.php'; break;
  case 'leads': require __DIR__ . '/leads.php'; break;
  case 'news': require __DIR__ . '/news.php'; break;
  case 'tour':
    // start — устройство запомнили, обучение начинается; skip / done — обучение отмечено пройденным; sec — тур одного раздела
    if ($isPost && csrf_ok()) {
      $act = (string)($_POST['act'] ?? 'done'); $u = admin_user();
      if (isset($_POST['sec'])) a_tour_done($u, (string)$_POST['sec']);
      else { a_dev_mark($u); if ($act !== 'start') a_tour_done($u); }
    }
    json_out(['ok' => true]);
  case 'settings': case 'users': case 'account': case 'backups': case 'history': case 'help': require __DIR__ . '/system.php'; break;
  default: http_response_code(404); a_head('Не найдено'); echo '<div class="a-card"><h1>Раздел не найден</h1><p><a href="/admin">На главную админки</a></p></div>'; a_foot();
}
