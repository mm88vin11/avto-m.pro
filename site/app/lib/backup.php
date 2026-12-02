<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function backups_dir() { $d = cfg('data_dir') . '/backups'; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }

/** Копия базы и фото в zip. $withPhotos=false — только база (быстро). */
function backup_create($withPhotos = true) {
  @set_time_limit(300);
  $dir = backups_dir();
  $stamp = date('Ymd-His');
  $tmpDb = "$dir/db-$stamp.sqlite";
  if (class_exists('SQLite3') && method_exists('SQLite3','backup')) {
    $source = new SQLite3(cfg('data_dir').'/avtom.sqlite',SQLITE3_OPEN_READONLY);
    $target = new SQLite3($tmpDb);
    try {
      $source->busyTimeout(5000);
      if (!$source->backup($target)) throw new RuntimeException('Не удалось создать копию базы.');
    } finally { $target->close(); $source->close(); }
  } else {
    db()->exec('VACUUM INTO ' . db()->quote($tmpDb));
  }
  $zipPath = "$dir/avtom-$stamp" . ($withPhotos ? '' : '-db') . '.zip';
  $z = new ZipArchive();
  if ($z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { @unlink($tmpDb); throw new RuntimeException('Не удалось создать архив.'); }
  $z->addFile($tmpDb, 'data/avtom.sqlite');
  if ($withPhotos) {
    foreach (glob(uploads_dir() . '/*') as $f) $z->addFile($f, 'uploads/p/' . basename($f));
    foreach (glob(site_images_dir() . '/*') as $f) $z->addFile($f, 'uploads/site/' . basename($f));
  }
  $z->addFromString('README.txt', "Резервная копия сайта AVTO-M от " . date('d.m.Y H:i') . ".\nВосстановление: data/avtom.sqlite → app/data/avtom.sqlite, uploads/p и uploads/site → в те же папки (см. docs/DEPLOY.md, раздел «Резервные копии»).\n");
  $z->close();
  @unlink($tmpDb);
  backup_prune();
  return basename($zipPath);
}
function backup_prune() {
  $files = glob(backups_dir() . '/avtom-*.zip');
  rsort($files);
  foreach (array_slice($files, (int)cfg('backup_keep', 14)) as $f) @unlink($f);
}
function backups_list() {
  $out = [];
  foreach (glob(backups_dir() . '/avtom-*.zip') as $f) $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
  usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
  return $out;
}
/**
 * Восстановление из скачанной копии (01.12). Берём data/avtom.sqlite и фото из архива, проверяем базу,
 * текущее состояние перед заменой сохраняем отдельной копией (её видно в списке). Возвращает текст для владельца.
 */
function backup_restore($zipFile) {
  @set_time_limit(300);
  $z = new ZipArchive();
  if ($z->open($zipFile) !== true) throw new RuntimeException('Это не архив резервной копии.');
  $st = $z->statName('data/avtom.sqlite');
  if (!$st || $st['size'] < 1024 || $st['size'] > 300 * 1048576) { $z->close(); throw new RuntimeException('В архиве нет базы сайта (data/avtom.sqlite). Выберите архив, скачанный в этом разделе.'); }
  $tmp = backups_dir() . '/restore-' . bin2hex(random_bytes(4)) . '.sqlite';
  $in = $z->getStream('data/avtom.sqlite'); $out = fopen($tmp, 'wb');
  if (!$in || !$out) { $z->close(); throw new RuntimeException('Не удалось прочитать архив.'); }
  stream_copy_to_stream($in, $out); fclose($in); fclose($out);
  try {
    $p = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($p->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') throw new RuntimeException('База в архиве повреждена.');
    $has = fn($t) => (bool)$p->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $p->quote($t))->fetchColumn();
    if (!$has('products') || !$has('users') || !$has('settings')) throw new RuntimeException('Это архив не от сайта AVTO-M.');
    $stat = ['товаров' => (int)$p->query('SELECT COUNT(*) FROM products')->fetchColumn(), 'заявок' => $has('leads') ? (int)$p->query('SELECT COUNT(*) FROM leads')->fetchColumn() : 0, 'сотрудников' => (int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()];
    $p = null;
  } catch (Throwable $e) { @unlink($tmp); $z->close(); throw $e instanceof RuntimeException ? $e : new RuntimeException('База в архиве не читается.'); }
  // фото: только картинки с простыми именами, существующие не трогаем
  $photos = 0;
  for ($i = 0; $i < $z->numFiles; $i++) {
    $n = (string)$z->getNameIndex($i);
    if (!preg_match('~^uploads/(p|site)/([a-z0-9._-]+)$~i', $n, $m) || !files_sync_name($m[2]) || strpos($m[2], '..') !== false) continue;
    $dest = ($m[1] === 'p' ? uploads_dir() : site_images_dir()) . '/' . $m[2];
    if (is_file($dest)) continue;
    $s = $z->getStream($n); if (!$s) continue;
    $o = fopen($dest, 'wb'); if ($o) { stream_copy_to_stream($s, $o); fclose($o); $photos++; } fclose($s);
  }
  $z->close();
  // текущая база — отдельной копией, затем замена файла (журнал WAL сначала сливаем и обнуляем)
  $safe = backup_create(false);
  $dbf = cfg('data_dir') . '/avtom.sqlite';
  db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
  if (!@rename($tmp, $dbf)) { @unlink($tmp); throw new RuntimeException('Не удалось заменить файл базы — проверьте права на папку данных.'); }
  foreach (['-wal', '-shm'] as $x) @unlink($dbf . $x);
  files_sync(true);
  $parts = []; foreach ($stat as $k => $v) $parts[] = $k . ': ' . $v;
  $msg = 'Восстановлено из копии (' . implode(', ', $parts) . ', фото добавлено: ' . $photos . '). Прежнее состояние сохранено копией ' . $safe . '.';
  // итог показываем после входа: сессия при восстановлении сбрасывается (сотрудники — из копии)
  try { $n = new PDO('sqlite:' . $dbf, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $n->prepare('REPLACE INTO settings (key, value, updated_at) VALUES (?, ?, ?)')->execute(['admin_notice', json_encode($msg, JSON_UNESCAPED_UNICODE), now()]); $n = null; } catch (Throwable $e) {}
  return $msg;
}

/** Ежедневная автокопия: вызывается из админки и из /cron. Не чаще раза в 20 часов. */
function backup_auto() {
  $last = 0;
  foreach (glob(backups_dir() . '/avtom-*.zip') as $f) $last = max($last, filemtime($f));
  if (time() - $last < 20 * 3600) return null;
  try { return backup_create(true); } catch (Throwable $e) { log_err('backup: ' . $e->getMessage()); return null; }
}
