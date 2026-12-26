<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

const BACKUP_DB_LIMIT = 1073741824; // 1 GiB uncompressed

function backups_dir() {
  $d=cfg('data_dir').'/backups';
  if (!is_dir($d)) @mkdir($d,0750,true);
  return $d;
}

/** Создание, восстановление и удаление старых архивов не должны пересекаться. */
function backup_locked(callable $action) {
  $lock=@fopen(backups_dir().'/.backup.lock','c');
  if (!$lock) throw new RuntimeException('Нет доступа к папке резервных копий.');
  try {
    if (!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Другая операция с копиями ещё выполняется.');
    @set_time_limit(600);
    return $action();
  } finally { fclose($lock); }
}

function backup_space(string $path,int $bytes): void {
  clearstatcache(true,$path);
  $free=function_exists('disk_free_space') ? @disk_free_space($path) : false;
  if ($free===false) throw new RuntimeException('Не удалось проверить свободное место в хранилище.');
  if ($free<$bytes+16777216) throw new RuntimeException('Недостаточно места для безопасной операции. Нужно свободно хотя бы '.ceil(($bytes+16777216)/1048576).' МиБ.');
}

function backup_db_bytes(PDO $db): int {
  return (int)$db->query('PRAGMA page_count')->fetchColumn() * (int)$db->query('PRAGMA page_size')->fetchColumn();
}

function backup_cleanup_temp(string $file): void {
  foreach (['','-wal','-shm','-journal'] as $suffix) if (is_file($file.$suffix)) @unlink($file.$suffix);
}

/** SQLite's online backup includes committed WAL pages and changes the destination atomically. */
function backup_sqlite_copy(string $from,string $to,bool $new): void {
  $source=new SQLite3($from,SQLITE3_OPEN_READONLY);
  $target=null;
  try {
    $source->busyTimeout(5000);
    $target=new SQLite3($to,SQLITE3_OPEN_READWRITE | ($new?SQLITE3_OPEN_CREATE:0));
    $target->busyTimeout(5000);
    if (!@$source->backup($target)) throw new RuntimeException('SQLite не смогла завершить копирование. Проверьте место на диске и повторите после завершения импорта.');
  } finally {
    if ($target) $target->close();
    $source->close();
  }
}

function backup_photo_name(string $name): bool {
  return (bool)preg_match('~^[a-z0-9_-][a-z0-9._-]*\.(webp|jpe?g|png|gif|ico)$~iD',$name)
    && !str_contains($name,'..') && !preg_match('~\.(?:php\d*|phtml|phar|cgi|pl|sh|py)\.~i',$name);
}

/** PHP читает изображения по одному. Уже сжатые файлы не пережимаем. */
function backup_add_photos(ZipArchive $z,string $dir,string $sub): int {
  $bytes=0;
  foreach (new DirectoryIterator($dir) as $entry) {
    $name=$entry->getFilename();
    if (!backup_photo_name($name) || $entry->isLink() || !$entry->isFile()) continue;
    $size=$entry->getSize();
    $path="uploads/$sub/$name";
    if (!$entry->isReadable() || !$size || $size>IMG_MAX_BYTES || !$z->addFile($entry->getPathname(),$path)
        || !$z->setCompressionName($path,ZipArchive::CM_STORE)) {
      throw new RuntimeException('Не удалось добавить изображение в резервную копию.');
    }
    $bytes+=$size+512;
  }
  return $bytes;
}

/** Опубликовать архив можно только после успешного close и проверки записанной базы. */
function backup_write(bool $withPhotos,bool $prune): string {
  $dir=backups_dir();
  $db=db();
  $size=backup_db_bytes($db);
  if (!$size) throw new RuntimeException('Не удалось определить размер базы.');
  if (!$prune && $size>BACKUP_DB_LIMIT) throw new RuntimeException('Текущая база превышает 1 ГиБ. Для безопасного возврата потребуется помощь хостинга.');
  backup_space($dir,2*$size);
  $id=bin2hex(random_bytes(12));
  $tmp="$dir/.db-$id.sqlite";
  $part="$dir/.archive-$id.part";
  $name='avtom-'.date('Ymd-His').'-'.random_int(100000,999999).($withPhotos?'':'-db').'.zip';
  $z=null;
  $open=false;
  try {
    if (method_exists('SQLite3','backup')) backup_sqlite_copy(cfg('data_dir').'/avtom.sqlite',$tmp,true);
    else $db->exec('VACUUM INTO '.$db->quote($tmp));
    $size=filesize($tmp);
    if (!$size || $size<1024) throw new RuntimeException('Копия базы не записана.');
    $z=new ZipArchive();
    if ($z->open($part,ZipArchive::CREATE|ZipArchive::EXCL)!==true) throw new RuntimeException('Не удалось создать архив.');
    $open=true;
    if (!$z->addFile($tmp,'data/avtom.sqlite') || !$z->setCompressionName('data/avtom.sqlite',ZipArchive::CM_DEFLATE,1)) {
      throw new RuntimeException('Не удалось добавить базу в архив.');
    }
    $extra=$withPhotos ? backup_add_photos($z,uploads_dir(),'p')+backup_add_photos($z,site_images_dir(),'site') : 0;
    backup_space($dir,$size+$extra);
    if (!$z->addFromString('README.txt','Резервная копия AVTO-M от '.date('d.m.Y H:i').".\nДля восстановления загрузите архив в разделе «Резервные копии».\n")) {
      throw new RuntimeException('Не удалось записать описание копии.');
    }
    $count=$z->numFiles;
    if (isset($GLOBALS['avtom_budget']) && method_exists($z,'registerProgressCallback')) {
      $z->registerProgressCallback(0.01,static function () { ($GLOBALS['avtom_budget'])(); });
    }
    $closed=@$z->close();
    $open=false;
    if (!$closed) throw new RuntimeException('Не удалось завершить запись архива. Проверьте свободное место.');
    $check=new ZipArchive();
    if ($check->open($part,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true) throw new RuntimeException('Записанный архив не читается.');
    try {
      $st=$check->statName('data/avtom.sqlite');
      if (!$st || $st['size']!==$size || $check->numFiles!==$count || sprintf('%08x',$st['crc'])!==hash_file('crc32b',$tmp)) {
        throw new RuntimeException('Размер или контрольная сумма копии не совпадает.');
      }
    } finally { $check->close(); }
    if (file_exists("$dir/$name") || !@rename($part,"$dir/$name")) throw new RuntimeException('Не удалось сохранить архив. Проверьте права на папку копий.');
    if ($prune) backup_prune($name);
    return $name;
  } finally {
    if ($open) { @$z->unchangeAll(); @$z->close(); }
    if (is_file($part)) @unlink($part);
    backup_cleanup_temp($tmp);
  }
}

function backup_create($withPhotos = true) {
  return backup_locked(static fn()=>backup_write((bool)$withPhotos,true));
}

function backup_prune(string $current='') {
  $remaining=max(1,(int)cfg('backup_keep',14))-($current===''?0:1);
  foreach (backups_list() as $archive) {
    if ($archive['name']===$current) continue;
    if ($remaining--<=0) @unlink(backups_dir().'/'.$archive['name']);
  }
}

function backups_list() {
  $out=[];
  foreach (glob(backups_dir().'/avtom-*.zip') ?: [] as $f) {
    if (is_file($f) && !is_link($f)) $out[]=['name'=>basename($f),'size'=>filesize($f),'time'=>filemtime($f)];
  }
  usort($out,fn($a,$b)=>$b['time'] <=> $a['time'] ?: strcmp($b['name'],$a['name']));
  return $out;
}

/** Ограничиваем поток заявленным размером и сверяем записанные байты с CRC архива. */
function backup_extract(ZipArchive $z,array $st,string $file): void {
  $in=$z->getStream($st['name']);
  if (!$in) throw new RuntimeException('Не удалось открыть файл из архива.');
  $out=null;
  try {
    $out=@fopen($file,'xb');
    if (!$out) throw new RuntimeException('Не удалось создать временный файл.');
    $hash=hash_init('crc32b');
    $left=$st['size'];
    while ($left>0) {
      $data=@fread($in,min(262144,$left));
      if ($data===false || $data==='' || @fwrite($out,$data)!==strlen($data)) throw new RuntimeException('Запись прервана. Проверьте архив и место на диске.');
      $left-=strlen($data);
      hash_update($hash,$data);
    }
    if (@fread($in,1)!=='' || !feof($in) || !fflush($out) || fstat($out)['size']!==$st['size']
        || hash_final($hash)!==sprintf('%08x',$st['crc'])) throw new RuntimeException('Размер или контрольная сумма файла в архиве не совпадает.');
  } finally {
    if ($out) fclose($out);
    fclose($in);
  }
}

function backup_validate(PDO $p): array {
  $p->exec('PRAGMA trusted_schema=OFF');
  if ($p->query('PRAGMA integrity_check(1)')->fetchColumn()!=='ok' || $p->query('PRAGMA foreign_key_check')->fetch()) {
    throw new RuntimeException('База в архиве повреждена.');
  }
  $version=(int)$p->query('PRAGMA user_version')->fetchColumn();
  if ($version>DB_SCHEMA_VERSION) throw new RuntimeException('Для этой копии нужна более новая версия сайта.');
  $has=static fn($table)=>(bool)$p->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=".$p->quote($table))->fetchColumn();
  $required=['products'=>['id','name','slug','sku'],'users'=>['id','login','pass_hash'],'settings'=>['key','value','updated_at']];
  if ($version>=27) $required['catalog_generation']=['id','token'];
  if ($version>=31) $required['product_sequence']=['slot','last_id'];
  if ($version>=32) $required['users']=array_merge($required['users'], ['name','role','active','permissions','auth_version']);
  foreach ($required as $table=>$fields) {
    if ($version<1 || !$has($table) || array_diff($fields,array_column($p->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),'name'))) {
      throw new RuntimeException('Нет обязательных таблиц или полей базы AVTO-M.');
    }
  }
  return ['товаров'=>(int)$p->query('SELECT COUNT(*) FROM products')->fetchColumn(),
    'заявок'=>$has('leads')?(int)$p->query('SELECT COUNT(*) FROM leads')->fetchColumn():0,
    'сотрудников'=>(int)$p->query('SELECT COUNT(*) FROM users')->fetchColumn()];
}

function backup_restore($zipFile) {
  return backup_locked(static function () use ($zipFile) {
    if (!method_exists('SQLite3','backup')) throw new RuntimeException('Для безопасного восстановления включите расширение SQLite3 на хостинге.');
    // Keep scheduled imports and the XML writer off the live database until SQLite commits.
    $jobs=@fopen(cfg('data_dir').'/market-jobs.lock','c');
    if (!$jobs || !flock($jobs,LOCK_EX|LOCK_NB)) throw new RuntimeException('Дождитесь завершения фонового задания и повторите восстановление.');
    $z=new ZipArchive();
    if ($z->open($zipFile,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true) throw new RuntimeException('Это не архив резервной копии.');
    $dir=backups_dir();
    $tmp="$dir/.restore-".bin2hex(random_bytes(12)).'.sqlite';
    $written=[];
    $done=false;
    $p=null;
    try {
      $st=$z->statName('data/avtom.sqlite');
      if (!$st || $st['size']<1024) throw new RuntimeException('Нет базы сайта data/avtom.sqlite. Выберите архив из раздела «Резервные копии».');
      if ($st['size']>BACKUP_DB_LIMIT) throw new RuntimeException('Размер базы после распаковки превышает 1 ГиБ.');
      backup_space($dir,$st['size']);
      backup_extract($z,$st,$tmp);
      $p=new PDO('sqlite:'.$tmp,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
      $stats=backup_validate($p);
      $photos=backup_restore_photos($z,$written);
      $db=db();
      $version=$db->query('PRAGMA data_version')->fetchColumn();
      $safe=backup_write(false,false); // Never rotate earlier archives during a restore.
      $parts=[]; foreach ($stats as $k=>$v) $parts[]="$k: $v";
      $msg='Восстановлено из копии ('.implode(', ',$parts).', фото добавлено: '.$photos.'). Прежнее состояние сохранено копией '.$safe.'.';
      $p->prepare("REPLACE INTO settings (key,value,updated_at) VALUES ('admin_notice',?,?)")->execute([json_encode($msg,JSON_UNESCAPED_UNICODE),now()]);
      $size=backup_db_bytes($p);
      $p=null;
      // WAL and the growing main file can coexist until SQLite finishes its checkpoint.
      backup_space(cfg('data_dir'),$size+max(0,$size-backup_db_bytes($db)));
      if ($version!==$db->query('PRAGMA data_version')->fetchColumn()) throw new RuntimeException('Во время проверки база изменилась. Дождитесь завершения записи и повторите восстановление.');
      backup_sqlite_copy($tmp,cfg('data_dir').'/avtom.sqlite',false);
      $done=true;
      unset($GLOBALS['avtom_settings_cache']);
      return $msg;
    } catch (PDOException $e) {
      throw new RuntimeException('Не удалось проверить базу из архива. Текущая база сохранена.',0,$e);
    } finally {
      $p=null;
      $z->close();
      backup_cleanup_temp($tmp);
      if (!$done) foreach ($written as $file) @unlink($file);
      fclose($jobs);
    }
  });
}

/** Не переписываем действующие фото и не сканируем всю медиатеку после восстановления базы. */
function backup_restore_photos(ZipArchive $z,array &$written): int {
  $dirs=['p'=>uploads_dir(),'site'=>site_images_dir()];
  $mirror=files_mirror_dir();
  $photos=0;
  for ($i=0;$i<$z->numFiles;$i++) {
    $path=$z->getNameIndex($i);
    if (!preg_match('~^uploads/(p|site)/([^/]+)$~D',$path,$m) || !backup_photo_name($m[2])) continue;
    $dest=$dirs[$m[1]].'/'.$m[2];
    if (is_file($dest) || is_link($dest)) continue;
    $st=$z->statIndex($i);
    if (!$st || $st['size']<1 || $st['size']>IMG_MAX_BYTES) throw new RuntimeException('Недопустимый размер изображения в копии.');
    $targets=[$dest];
    if ($mirror) {
      $d=$mirror.'/'.$m[1];
      if (!is_dir($d) && !@mkdir($d,0750,true) && !is_dir($d)) throw new RuntimeException('Не удалось создать папку зеркала изображений.');
      $copy=$d.'/'.$m[2];
      if (!is_file($copy) && !is_link($copy)) $targets[]=$copy;
    }
    foreach ($targets as $target) {
      $folder=dirname($target);
      backup_space($folder,$st['size']);
      $temp=$folder.'/.image-'.bin2hex(random_bytes(10)).'.part';
      try {
        if ($target===$dest) {
          backup_extract($z,$st,$temp);
          if (!@getimagesize($temp)) throw new RuntimeException('Повреждённое изображение в архиве.');
        } elseif (!@copy($dest,$temp) || filesize($temp)!==$st['size']) throw new RuntimeException('Не удаётся записать зеркало изображения.');
        if (file_exists($target) || is_link($target)) continue;
        if (!@rename($temp,$target)) throw new RuntimeException('Не удаётся сохранить восстановленное изображение.');
        $written[]=$target;
      } finally { if (is_file($temp)) @unlink($temp); }
    }
    $photos++;
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
  }
  return $photos;
}

/** Ежедневная автоматическая копия. Проверка повторяется под блокировкой. */
function backup_auto() {
  $due=static function () {
    foreach (glob(backups_dir().'/avtom-*.zip') ?: [] as $f) if (filemtime($f)>time()-20*3600) return false;
    return true;
  };
  if (!$due()) return null;
  try { return backup_locked(static fn()=>$due()?backup_write(true,true):null); }
  catch (Throwable $e) { log_err('backup: '.$e->getMessage()); return null; }
}
