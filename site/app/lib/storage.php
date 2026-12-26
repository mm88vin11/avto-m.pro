<?php
/**
 * Постоянное хранилище (01.12.2026): данные сайта живут ВНЕ папки сайта, поэтому перезаливка архива —
 * даже с удалением старой папки — ничего не сбрасывает: ни товары, ни заявки, ни пароли админки, ни фото.
 *
 * Где: рядом с корнем сайта, на уровень выше веб-корня (не открывается из интернета), например
 *   ~/www/bazadigital.ru/avto-m  →  ~/www/avtom-data-bazadigital.ru-avto-m
 *   ~/www/avto-m.pro             →  ~/www/avtom-data-avto-m.pro
 * Если хостинг не даёт писать выше веб-корня — всё остаётся, как раньше, в app/data.
 * Свой путь можно задать в app/config.php: 'data_dir' => '/полный/путь' (тогда автоматика выключена).
 *
 * Переезд: при первом запуске новой версии база из app/data копируется наружу целиком (VACUUM INTO — согласованная
 * копия), вместе с солью шифрования, сессиями и резервными копиями; старый файл остаётся как avtom-moved-<дата>.sqlite.
 *
 * Фото (uploads/p и uploads/site) должны лежать в папке сайта — их показывает браузер. Поэтому у них есть зеркало
 * в хранилище (files/p, files/site): новое фото сразу копируется туда, а если после перезаливки в папке сайта
 * фото не хватает — оно возвращается из зеркала при первом же заходе.
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Папка данных внутри сайта (как было до 01.12) */
function storage_inside_dir() { return APP_DIR . '/data'; }

/** Папка данных снаружи. Запоминается в app/data/.store-path, чтобы запуск без веб-сервера (cron, консоль) нашёл её же. */
function storage_outside_dir() {
  $ptr = storage_inside_dir() . '/.store-path';
  if (is_file($ptr)) { $p = trim((string)@file_get_contents($ptr)); if ($p !== '' && is_dir($p)) return $p; }
  $doc = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
  if ($doc === '' || PHP_SAPI === 'cli' || (PHP_SAPI === 'cli-server' && !cfg('storage_auto'))) return null; // консоль и локальный просмотр — без автоматики
  $web = rtrim(str_replace('\\', '/', realpath(WEB_DIR) ?: WEB_DIR), '/');
  $root = rtrim(str_replace('\\', '/', realpath($doc) ?: $doc), '/');
  if ($root === '' || strpos($web . '/', $root . '/') !== 0) return null; // сайт не внутри веб-корня — не угадываем
  $parent = dirname($root);
  if ($parent === '' || $parent === '/' || $parent === '.' || !is_dir($parent) || !is_writable($parent)) return null;
  $rel = trim(substr($web, strlen($root)), '/');
  $name = 'avtom-data-' . trim(preg_replace('~[^a-z0-9.]+~i', '-', basename($root) . ($rel !== '' ? '-' . $rel : '')), '-');
  return $parent . '/' . $name;
}

/** Выбор папки данных. Вызывается из bootstrap, если data_dir не задан в config.php. */
function storage_pick() {
  $in = storage_inside_dir();
  try {
    $out = storage_outside_dir();
    if (!$out) return $in;
    if (is_file($out . '/avtom.sqlite')) { storage_remember($out); return $out; }
    if (!is_dir($out) && !@mkdir($out, 0750, true)) return $in;
    if (!is_writable($out)) return $in;
    @file_put_contents($out . '/.htaccess', "Require all denied\nDeny from all\n");
    if (is_file($in . '/avtom.sqlite') && !storage_move($in, $out)) return $in;
    storage_remember($out);
    return $out;
  } catch (Throwable $e) {
    error_log('storage: ' . $e->getMessage());
    return $in;
  }
}

function storage_remember($out) {
  $in = storage_inside_dir();
  if (!is_dir($in)) @mkdir($in, 0750, true);
  $ptr = $in . '/.store-path';
  if (!is_file($ptr) || trim((string)@file_get_contents($ptr)) !== $out) @file_put_contents($ptr, $out . "\n", LOCK_EX);
}

/** Перенос данных из app/data наружу. true — перенесено. */
function storage_move($in, $out) {
  $lock = @fopen($out . '/.move.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX)) return false;
  try {
    if (is_file($out . '/avtom.sqlite')) return true; // перенёс соседний запрос
    // всё, кроме самой базы и одноразовых файлов: соль (ключ шифрования пароля почты), сессии, резервные копии, журнал
    storage_copy_tree($in, $out, ['avtom.sqlite', 'avtom.sqlite-wal', 'avtom.sqlite-shm', '.htaccess', '.store-path', 'setup-code.txt', '.move.lock']);
    $tmp = $out . '/avtom.sqlite.part';
    @unlink($tmp);
    $src = new PDO('sqlite:' . $in . '/avtom.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $src->exec('PRAGMA busy_timeout = 10000');
    $src->exec('VACUUM INTO ' . $src->quote($tmp));
    $src = null;
    $chk = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $ok = $chk->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
    $chk = null;
    if (!$ok || !@rename($tmp, $out . '/avtom.sqlite')) { @unlink($tmp); return false; }
    $old = $in . '/avtom-moved-' . date('Ymd-His') . '.sqlite';
    foreach (['', '-wal', '-shm'] as $x) if (is_file($in . '/avtom.sqlite' . $x)) @rename($in . '/avtom.sqlite' . $x, $old . $x);
    @file_put_contents($out . '/moved.txt', 'Данные перенесены из ' . $in . ' ' . date('d.m.Y H:i') . "\n", FILE_APPEND);
    return true;
  } catch (Throwable $e) {
    error_log('storage move: ' . $e->getMessage());
    @unlink($out . '/avtom.sqlite.part');
    return false;
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}

function storage_copy_tree($from, $to, array $skip = []) {
  foreach (scandir($from) ?: [] as $n) {
    if ($n === '.' || $n === '..' || in_array($n, $skip, true) || preg_match('~^avtom-moved-~', $n)) continue;
    $a = $from . '/' . $n; $b = $to . '/' . $n;
    if (is_dir($a)) { if (!is_dir($b)) @mkdir($b, 0750, true); storage_copy_tree($a, $b); }
    elseif (!is_file($b)) @copy($a, $b);
  }
}

/* ---------- зеркало фото ---------- */

/** Папка зеркала или null (данные лежат в app/data — зеркалить незачем, папка сайта та же) */
function files_mirror_dir() {
  $d = rtrim((string)cfg('data_dir'), '/');
  if ($d === '' || (realpath($d) ?: $d) === (realpath(storage_inside_dir()) ?: storage_inside_dir())) return null;
  return $d . '/files';
}

/**
 * Сверка фото с зеркалом в обе стороны: новое в папке сайта → в зеркало, пропавшее из папки сайта → обратно.
 * Без $force — не чаще раза в 10 минут; сразу — если в папке сайта нет отметки (свежая распаковка).
 */
function files_sync($force = false) {
  $m = files_mirror_dir();
  if (!$m) return;
  $mark = WEB_DIR . '/uploads/p/.synced';
  if (!$force && is_file($mark) && filemtime($mark) > time() - 600) return;
  foreach (['p', 'site'] as $sub) {
    $web = WEB_DIR . '/uploads/' . $sub; $mir = $m . '/' . $sub;
    if (!is_dir($web)) @mkdir($web, 0755, true);
    if (!is_dir($mir)) @mkdir($mir, 0750, true);
    $a = array_flip(array_filter(scandir($web) ?: [], 'files_sync_name'));
    $b = array_flip(array_filter(scandir($mir) ?: [], 'files_sync_name'));
    foreach ($a as $n => $_) if (!isset($b[$n])) @copy("$web/$n", "$mir/$n");
    foreach ($b as $n => $_) if (!isset($a[$n])) @copy("$mir/$n", "$web/$n");
  }
  @touch($mark);
}
function files_sync_name($n) { return $n !== '' && $n[0] !== '.' && preg_match('~\.(webp|jpe?g|png|gif|svg)$~i', $n); }

/** Удаление фото — и из зеркала, иначе сверка вернёт его обратно */
function files_forget($sub, $pattern) {
  $m = files_mirror_dir();
  if ($m) foreach (glob($m . '/' . $sub . '/' . $pattern) ?: [] as $f) @unlink($f);
}
