<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

const IMG_WIDTHS = [400, 800, 1400];
const IMG_MAX_BYTES = 20 * 1024 * 1024;

const MP_PHOTO_DOMAINS = ['wbbasket.ru','wb.ru','wbcontent.net','wb-basket.ru','ozone.ru','ozonusercontent.com','avatars.mds.yandex.net','avatars.mds.yandex.ru'];

function mp_photo_url_ok($url) {
  if (!is_string($url) || strlen($url) > 2048 || preg_match('~[\s|\\\\]~', $url)) return false;
  $p = parse_url($url);
  if (($p['scheme'] ?? '') !== 'https' || isset($p['port']) || isset($p['user']) || empty($p['path'])) return false;
  $host = strtolower($p['host'] ?? '');
  foreach (MP_PHOTO_DOMAINS as $domain) if ($host === $domain || str_ends_with($host, '.' . $domain)) return true;
  return false;
}

function mp_photo_csp() {
  return implode(' ', array_map(fn($d) => "https://$d https://*.$d", MP_PHOTO_DOMAINS));
}

function uploads_dir() { $d = WEB_DIR . '/uploads/p'; if (!is_dir($d)) @mkdir($d, 0755, true); return $d; }

/** Адрес варианта фото нужной ширины. $ph — строка photos или массив с file/ext. */
function img_url($ph, $w = 800) {
  if (!$ph) return '';
  if (($ph['ext'] ?? '') === 'cdn') return mp_photo_url_ok($ph['file']) ? $ph['file'] : '';
  $w = in_array($w, IMG_WIDTHS) ? $w : 800;
  return '/uploads/p/' . $ph['file'] . '-' . $w . '.' . ($ph['ext'] ?? 'webp');
}
function img_srcset($ph) { if (($ph['ext'] ?? '') === 'cdn') return img_url($ph); return implode(', ', array_map(fn($w) => img_url($ph, $w) . ' ' . $w . 'w', IMG_WIDTHS)); }
/** Большой JPEG для соцсетей и разметки Product */
function img_og($ph) { if (($ph['ext'] ?? '') === 'cdn') return img_url($ph); return $ph ? '/uploads/p/' . $ph['file'] . '-og.jpg' : ''; }

/**
 * Принимает файл (путь), проверяет, что это изображение, пересохраняет в нужные размеры (EXIF и прочие метаданные удаляются).
 * Возвращает id записи в photos или бросает исключение с понятным текстом.
 */
function image_import($path, $origName = '') {
  if (!is_file($path) || filesize($path) > IMG_MAX_BYTES) throw new RuntimeException('Файл больше 20 МБ.');
  $info = @getimagesize($path);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) throw new RuntimeException('Нужен файл JPG, PNG или WebP.');
  [$w, $h] = $info;
  if ($w < 200 || $h < 200) throw new RuntimeException('Фото слишком маленькое — нужно хотя бы 200×200 точек.');
  if ($w * $h > 40000000) throw new RuntimeException('Слишком большое разрешение — уменьшите фото до 6000 точек по большей стороне.');
  @ini_set('memory_limit', '512M');
  switch ($info[2]) {
    case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($path); break;
    case IMAGETYPE_PNG: $src = @imagecreatefrompng($path); break;
    case IMAGETYPE_WEBP: $src = @imagecreatefromwebp($path); break;
    default: $src = @imagecreatefromgif($path);
  }
  if (!$src) throw new RuntimeException('Не получилось прочитать фото.');
  if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
    $exif = @exif_read_data($path);
    $o = (int)($exif['Orientation'] ?? 1);
    if ($o === 3) $src = imagerotate($src, 180, 0);
    elseif ($o === 6) $src = imagerotate($src, -90, 0);
    elseif ($o === 8) $src = imagerotate($src, 90, 0);
    $w = imagesx($src); $h = imagesy($src);
  }
  // PNG и WebP с прозрачным фоном сохраняем с прозрачностью (вырезанные товары, иллюстрации), остальное — на белом
  $alpha = in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_WEBP], true) && image_has_alpha($src, $w, $h) && function_exists('imagewebp');
  $flat = imagecreatetruecolor($w, $h);
  if ($alpha) {
    imagealphablending($flat, false); imagesavealpha($flat, true);
    imagefill($flat, 0, 0, imagecolorallocatealpha($flat, 0, 0, 0, 127));
  } else imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
  imagecopy($flat, $src, 0, 0, 0, 0, $w, $h);
  imagedestroy($src);

  $ext = function_exists('imagewebp') ? 'webp' : 'jpg';
  $file = date('ym') . '-' . bin2hex(random_bytes(6));
  $dir = uploads_dir();
  foreach (IMG_WIDTHS as $tw) image_save_resized($flat, $w, $h, $tw, "$dir/$file-$tw.$ext", $ext, $alpha);
  image_save_resized($flat, $w, $h, 1200, "$dir/$file-og.jpg", 'jpg');
  imagedestroy($flat);
  files_sync(true); // копия в хранилище сразу
  return q_ins('photos', ['file' => $file, 'ext' => $ext, 'w' => $w, 'h' => $h, 'alpha' => $alpha ? 1 : 0, 'orig_name' => mb_substr($origName, 0, 120), 'created_at' => now()]);
}

/** Есть ли в картинке прозрачные пиксели (проверяем сетку 48×48) */
function image_has_alpha($im, $w, $h) {
  for ($y = 0; $y < 48; $y++) for ($x = 0; $x < 48; $x++) {
    $c = imagecolorat($im, (int)($x * ($w - 1) / 47), (int)($y * ($h - 1) / 47));
    if ((($c >> 24) & 0x7F) > 8) return true;
  }
  return false;
}

function image_save_resized($im, $w, $h, $tw, $dest, $ext, $alpha = false) {
  if ($w > $tw) { $nw = $tw; $nh = (int)round($h * $tw / $w); } else { $nw = $w; $nh = $h; }
  $dst = imagecreatetruecolor($nw, $nh);
  if ($alpha && $ext === 'webp') {
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
  } elseif ($ext === 'jpg') imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
  imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
  if ($ext === 'webp') imagewebp($dst, $dest, 84); else { imageinterlace($dst, true); imagejpeg($dst, $dest, 86); }
  imagedestroy($dst);
}

/** Удаляет фото, если оно больше нигде не используется */
function photo_delete_if_orphan($id) {
  $used = q_val('SELECT COUNT(*) FROM product_photos WHERE photo_id = ?', [$id])
    + q_val('SELECT COUNT(*) FROM categories WHERE photo_id = ?', [$id])
    + q_val('SELECT COUNT(*) FROM brands WHERE logo_photo_id = ?', [$id])
    + q_val("SELECT COUNT(*) FROM drafts WHERE data LIKE ?", ['%"id":' . (int)$id . '%']);
  foreach (array_keys(content_keys()) as $k) { $c = setting_raw('content.' . $k); if ($c && strpos(json_encode($c), '"photo_id":' . (int)$id) !== false) $used++; }
  if ($used) return false;
  $ph = q_one('SELECT * FROM photos WHERE id = ?', [$id]);
  if (!$ph) return false;
  if ($ph['ext'] === 'cdn') { q('DELETE FROM photos WHERE id = ?', [$id]); return; }
  foreach (glob(uploads_dir() . '/' . $ph['file'] . '-*') as $f) @unlink($f);
  files_forget('p', $ph['file'] . '-*');
  q('DELETE FROM photos WHERE id = ?', [$id]);
  return true;
}

/** HTTPS for the production site even when the link was pasted with http or www. */
function social_url(string $path): string {
  $url=site_url($path);
  return preg_replace('~^https?://(?:www\.)?avto-m\.pro(?=/|$)~i','https://avto-m.pro',$url);
}

/** Only the current gallery can select a marketplace image. No network I/O on page views. */
function product_social_path(array $photo): string {
  if (($photo['ext']??'')!=='cdn') {
    $own=img_og($photo);
    return $own!=='' && is_file(WEB_DIR.$own) ? $own : site_img('og');
  }
  if (empty($photo['id']) || !mp_photo_url_ok($photo['file']??'')) return site_img('og');
  return '/share/'.(int)$photo['id'].'-'.avito_photo_version($photo).'.jpg';
}

/** A bounded WebP-to-JPEG conversion for public link cards. Reuse an existing local original. */
function social_jpeg(array $photo, string $dir): ?string {
  $file=$dir.'/'.(int)$photo['id'].'-'.avito_photo_version($photo).'.jpg';
  if (is_file($file) && filesize($file)>0) return $file;
  if (!is_dir($dir) && !@mkdir($dir,0750,true) && !is_dir($dir)) return null;
  if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
  // One converter per host account. Do not queue external downloads on slow backends.
  $lock=@fopen($dir.'/generate.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return null;
  try {
    if (is_file($file) && filesize($file)>0) return $file;
    if (is_file($file.'.retry') && filemtime($file.'.retry') > time()-300) return null;
    $local=avito_photo_cache_path($photo);
    $raw=false;
    $limit=5*1024*1024;
    if (is_file($local) && filesize($local)<=$limit) $raw=@file_get_contents($local);
    if (!$raw && function_exists('curl_init') && mp_photo_url_ok($photo['file'])) {
      $ch=curl_init($photo['file']);
      $body='';
      curl_setopt_array($ch, [CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_TIMEOUT_MS=>2800,CURLOPT_CONNECTTIMEOUT_MS=>1100,CURLOPT_MAXFILESIZE=>$limit,
        CURLOPT_USERAGENT=>'AVTO-M/'.APP_VERSION,
        CURLOPT_WRITEFUNCTION=>static function($ch,$part)use(&$body,$limit){
          if(strlen($body)+strlen($part)>$limit) return 0;
          $body.=$part;
          return strlen($part);
        }]);
      if (curl_exec($ch) && curl_getinfo($ch,CURLINFO_RESPONSE_CODE)===200) $raw=$body;
      curl_close($ch);
    }
    $info=$raw ? @getimagesizefromstring($raw) : false;
    if (!$info || !in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_WEBP,IMAGETYPE_PNG],true)
      || min($info[0],$info[1])<100 || $info[0]*$info[1]>8000000 || !($src=@imagecreatefromstring($raw))) {
      @touch($file.'.retry');
      return null;
    }
    $tw=1200; $th=630; $scale=min($tw/$info[0],$th/$info[1]);
    $w=max(1,(int)round($info[0]*$scale));$h=max(1,(int)round($info[1]*$scale));
    $out=imagecreatetruecolor($tw,$th);
    imagefill($out,0,0,imagecolorallocate($out,255,255,255));
    imagecopyresampled($out,$src,intdiv($tw-$w,2),intdiv($th-$h,2),0,0,$w,$h,$info[0],$info[1]);
    $tmp=tempnam($dir,'share-');
    if (!$tmp || !imagejpeg($out,$tmp,87) || !filesize($tmp) || !rename($tmp,$file)) return null;
    if (is_file($file.'.retry')) @unlink($file.'.retry');
    return $file;
  } finally {
    if (!empty($tmp) && is_file($tmp)) @unlink($tmp);
    fclose($lock);
  }
}
function social_photo_response(string $slug, string $method): void {
  if (!in_array($method,['GET','HEAD'],true) || !preg_match('~^([1-9][0-9]{0,10})-([a-f0-9]{16})\.jpg$~D',$slug,$m)) not_found();
  $photo=q_one('SELECT ph.id,ph.ext,ph.file FROM photos ph
    JOIN product_photos pp ON pp.photo_id=ph.id JOIN products p ON p.id=pp.product_id
    LEFT JOIN categories c ON c.id=p.category_id
    WHERE ph.id=? AND p.published=1 AND COALESCE(c.published,1)=1 LIMIT 1',[(int)$m[1]]);
  if (!$photo || $photo['ext']!=='cdn' || !mp_photo_url_ok($photo['file']) || !hash_equals(avito_photo_version($photo),$m[2])) not_found();
  try { $file=social_jpeg($photo,cfg('data_dir').'/share-jpeg'); } catch (Throwable $e) { $file=null; }
  if (!$file) {
    $file=WEB_DIR.parse_url(site_img('og'),PHP_URL_PATH);
    if (!is_file($file)) $file=WEB_DIR.'/assets/img/og-default.jpg';
    $maxAge=120;
    header('X-Preview-Image: site');
  } else {
    $maxAge=86400;
    header('X-Preview-Image: product');
  }
  while (ob_get_level()) ob_end_clean();
  // An explicit expiry prevents mod_expires appending a second lifetime for all JPEGs.
  header('Expires: '.gmdate('D, d M Y H:i:s',time()+$maxAge).' GMT');
  header('Cache-Control: public, max-age='.$maxAge);
  header('Content-Type: image/jpeg');
  header('Content-Length: '.filesize($file));
  if ($method==='GET') readfile($file);
  exit;
}
