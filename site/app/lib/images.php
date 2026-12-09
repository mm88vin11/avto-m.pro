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
