<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

const ADMIN_SESSION_LIFETIME = 30 * 86400;
require_once __DIR__ . '/permissions.php';

function session_start_admin() {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $dir = cfg('data_dir') . '/sessions';
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  if (is_writable($dir)) session_save_path($dir);
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  ini_set('session.gc_maxlifetime', (string)ADMIN_SESSION_LIFETIME);
  session_name('avtom_admin');
  session_set_cookie_params(['lifetime' => ADMIN_SESSION_LIFETIME, 'path' => BASE . '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
  if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > ADMIN_SESSION_LIFETIME) { $_SESSION = []; session_regenerate_id(true); }
  $_SESSION['seen'] = time();
  if (!empty($_SESSION['uid']) && time() - (int)($_SESSION['cookie_at'] ?? 0) > 86400) {
    admin_session_cookie(time()+ADMIN_SESSION_LIFETIME);
    $_SESSION['cookie_at']=time();
  }
}

function admin_session_cookie(int $expires): void {
  setcookie(session_name(),$expires>time() ? session_id() : '',[
    'expires'=>$expires,'path'=>BASE.'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Lax'
  ]);
}

function admin_session_signature(array $u): string {
  return hash('sha256', implode('|', [$u['id'],$u['auth_version'],$u['role'],$u['permissions'],$u['pass_hash']]));
}

function admin_session_user(): ?array {
  if (empty($_SESSION['uid'])) return null;
  $u = q_one('SELECT * FROM users WHERE id=? AND active=1', [$_SESSION['uid']]);
  if (!$u) return null;
  $signature = admin_session_signature($u);
  if (isset($_SESSION['signature'])) return hash_equals($signature, $_SESSION['signature']) ? $u : null;
  // Однократное обновление действующего входа после миграции. Отозванные сеансы не возобновляются.
  if ((int)$u['auth_version'] !== 1 || !hash_equals(substr($u['pass_hash'], -12), $_SESSION['ph'] ?? '')) return null;
  $_SESSION['signature'] = $signature;
  unset($_SESSION['ph']);
  return $u;
}

function admin_set_session(array $u): void {
  session_start_admin();
  session_regenerate_id(true);
  $after = $_SESSION['after_login'] ?? null;
  $_SESSION = ['uid'=>$u['id'], 'signature'=>admin_session_signature($u), 'seen'=>time(), 'cookie_at'=>time()];
  if ($after !== null) $_SESSION['after_login'] = $after;
  $GLOBALS['avtom_admin_user'] = $u;
}

/** Сохранённые данные нужны и после session_write_close() во время вывода больших списков. */
function admin_user() {
  if (!array_key_exists('avtom_admin_user', $GLOBALS)) {
    session_start_admin();
    $GLOBALS['avtom_admin_user'] = admin_session_user();
    if (!$GLOBALS['avtom_admin_user'] && !empty($_SESSION['uid'])) {
      $_SESSION = [];
      session_regenerate_id(true);
    }
  }
  return $GLOBALS['avtom_admin_user'];
}
/** Проверка входа без старта сессии для обычных посетителей */
function admin_user_quiet() {
  if (empty($_COOKIE['avtom_admin'])) return null;
  return admin_user();
}
function is_owner() { $u = admin_user(); return $u && $u['role'] === 'owner'; }

function admin_login($login, $pass) {
  $ip = ip_hash();
  $since = time() - 900;
  q('DELETE FROM login_attempts WHERE at < ?', [time() - 86400]);
  if (q_val('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?', [$ip, $since]) >= 8) return 'Слишком много попыток. Подождите 15 минут.';
  $u = q_one('SELECT * FROM users WHERE login = ? AND active = 1', [trim($login)]);
  if (!$u || !password_verify($pass, $u['pass_hash'])) {
    q('INSERT INTO login_attempts (ip, login, at) VALUES (?, ?, ?)', [$ip, mb_substr($login, 0, 60), time()]);
    usleep(400000);
    return 'Неверный логин или пароль.';
  }
  // Вход с уже проверенным старым паролем не должен пережить параллельный сброс или передачу роли.
  $hash = password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT) ? password_hash($pass, PASSWORD_DEFAULT) : $u['pass_hash'];
  $changed = q('UPDATE users SET pass_hash=?,last_login=? WHERE id=? AND active=1 AND pass_hash=? AND auth_version=?',
    [$hash,now(),$u['id'],$u['pass_hash'],$u['auth_version']]);
  if (!$changed->rowCount()) return 'Доступ изменился. Войдите ещё раз.';
  $u['pass_hash'] = $hash;
  admin_set_session($u);
  q('DELETE FROM login_attempts WHERE ip = ?', [$ip]);
  admin_login_alert($u);
  return null;
}
/** Письмо о входе в админку на почту для заявок: кто вошёл, с какого устройства, когда.
    Отправляется после ответа браузеру — вход не ждёт почту. */
function admin_login_alert(array $u) {
  $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
  $name = (string)$u['name']; $login = (string)$u['login']; $when = date('d.m.Y H:i');
  register_shutdown_function(function () use ($ua, $name, $login, $when) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    try {
      $to = site('notify_emails'); if (!$to) return;
      mail_send($to, 'Вход в админку AVTO-M', '<p>Выполнен вход в админку сайта.</p><p><b>' . h($name) . '</b> (' . h($login) . ')<br>' . h($when) . '<br>' . h($ua) . '</p><p>Если это были не вы — смените пароль в «Профиле» и отключите доступ в «Менеджерах».</p>');
    } catch (Throwable $e) { if (function_exists('log_err')) log_err('login alert: ' . $e->getMessage()); }
  });
}
function admin_logout() {
  session_start_admin();
  if (!empty($_SESSION['uid']) && !empty($_SESSION['push_endpoint'])) {
    q('DELETE FROM admin_push WHERE user_id=? AND endpoint=?',[$_SESSION['uid'],$_SESSION['push_endpoint']]);
  }
  $_SESSION = [];
  $GLOBALS['avtom_admin_user'] = null;
  session_destroy();
  admin_session_cookie(time()-3600);
}

function csrf_token() {
  // После session_write_close() список уже отдаёт HTML. Токен остаётся в памяти запроса.
  if (!empty($_SESSION['csrf'])) return $_SESSION['csrf'];
  session_start_admin();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
  return $_SESSION['csrf'];
}
function csrf_field() { return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">'; }
function csrf_ok() { $t = (string)($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? ''); return $t !== '' && hash_equals(csrf_token(), $t); }

/**
 * Код первичной настройки. Где ищем (первое найденное):
 * 1) 'setup_code' в app/config.php — можно вписать свой;
 * 2) файл setup-code.txt в папке данных (кладёт сборка, tools/build.sh);
 * 3) файл app/data/setup-code.txt, если папка данных перенесена в настройках.
 * Нет нигде — сайт создаёт файл сам. Не удалось записать — setup_code_error() объясняет почему.
 */
function setup_code_files() {
  $a = [rtrim((string)cfg('data_dir'), '/') . '/setup-code.txt', APP_DIR . '/data/setup-code.txt'];
  return array_values(array_unique($a));
}
function setup_code() {
  $c = strtoupper(trim((string)cfg('setup_code', '')));
  if ($c !== '') return $c;
  foreach (setup_code_files() as $f) if (is_file($f)) { $c = strtoupper(trim((string)@file_get_contents($f))); if ($c !== '') return $c; }
  $f = setup_code_files()[0];
  $c = strtoupper(bin2hex(random_bytes(4)));
  return @file_put_contents($f, $c . "\n", LOCK_EX) ? $c : '';
}
function setup_code_error() {
  $d = rtrim((string)cfg('data_dir'), '/');
  if (!is_dir($d)) return 'Папки для данных нет и создать её не удалось. Создайте папку app/data и дайте ей права на запись (755).';
  if (!is_writable($d)) return 'Сайт не может записать файл в папку app/data. Дайте ей права на запись (755) или впишите свой код в app/config.php: \'setup_code\' => \'ВАШКОД\'.';
  return '';
}
function setup_code_clear() { foreach (setup_code_files() as $f) @unlink($f); }
function users_exist() { return (int)q_val('SELECT COUNT(*) FROM users') > 0; }
function password_problem($p) {
  if (!is_string($p) || str_contains($p, "\0") || !mb_check_encoding($p, 'UTF-8')) return 'Проверьте символы пароля.';
  if (strlen($p) > 72) return 'Пароль слишком длинный. Допустимо до 72 байт.';
  if (mb_strlen($p) < 10) return 'Пароль — не короче 10 символов.';
  if (preg_match('~^(.)\1+$~u', $p) || preg_match('~^(1234567890|qwerty|password|пароль)~iu', $p)) return 'Слишком простой пароль.';
  return null;
}

function private_headers() {
  header('X-Frame-Options: SAMEORIGIN');
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: same-origin');
  header('Cache-Control: no-store, max-age=0');
  header('X-Robots-Tag: noindex, nofollow');
  header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' " . mp_photo_csp() . " data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'none'");
}
