<?php
if (!defined('AVTOM')) exit;

function gallery_image_signature(string $bytes): ?string {
  $dimensions = @getimagesizefromstring($bytes);
  if (!$dimensions || $dimensions[0]*$dimensions[1]>20000000 || !function_exists('imagecreatefromstring')) return null;
  $image = @imagecreatefromstring($bytes);
  if (!$image) return null;
  $sample = imagecreatetruecolor(16,16);
  imagefill($sample,0,0,0xffffff);
  imagecopyresampled($sample,$image,0,0,0,0,16,16,$dimensions[0],$dimensions[1]);
  $pixels = '';
  for ($y=0;$y<16;$y++) for ($x=0;$x<16;$x++) {
    $rgb=imagecolorat($sample,$x,$y);
    $pixels.=chr(($rgb >> 16) & 255).chr(($rgb >> 8) & 255).chr($rgb & 255);
  }
  return sprintf('%04x', min(65535,(int)round(256*$dimensions[0]/$dimensions[1]))).bin2hex($pixels);
}

function gallery_images_match(string $a,string $b): bool {
  if ($a === '' || $b === '') return false;
  if ($a === $b) return true;
  if (strlen($a)!==1540 || strlen($b)!==1540) return false;
  $shapeA=hexdec(substr($a,0,4));
  $shapeB=hexdec(substr($b,0,4));
  if (abs($shapeA-$shapeB)>max($shapeA,$shapeB)*0.17) return false;
  $a=hex2bin(substr($a,4)); $b=hex2bin(substr($b,4));
  if ($a===false || $b===false) return false;
  if (abs($shapeA-$shapeB)<=8 && gallery_exact_pixels_match($a,$b)) return true;
  if (gallery_pixels_match($a,$b,0,0,0)) return true;
  // Permit a narrow CDN border or a slight shift. Keep distinct product text and details.
  foreach ([[0,0,1],[1,0,0],[-1,0,0],[0,1,0],[0,-1,0]] as [$x,$y,$crop]) {
    if (gallery_pixels_match($a,$b,$x,$y,$crop) ||
        ($crop && gallery_pixels_match($b,$a,0,0,$crop))) return true;
  }
  return false;
}

function gallery_exact_pixels_match(string $a,string $b): bool {
  $sum=$changed=0;
  for ($i=0;$i<768;$i++) {
    $diff=abs(ord($a[$i])-ord($b[$i]));
    $sum+=$diff;
    if ($diff>25) $changed++;
    if ($sum>2304 || $changed>19) return false;
  }
  return true;
}

function gallery_matches_saved_duplicate(string $a,string $b): bool {
  if ($a===$b) return true;
  if (strlen($a)!==1540 || strlen($b)!==1540 || abs(hexdec(substr($a,0,4))-hexdec(substr($b,0,4)))>8) return false;
  $a=hex2bin(substr($a,4));
  $b=hex2bin(substr($b,4));
  return $a!==false && $b!==false && gallery_exact_pixels_match($a,$b);
}

function gallery_pixels_match(string $a,string $b,int $dx,int $dy,int $crop): bool {
  $sum=$large=$detail=0;
  for ($y=1;$y<15;$y++) for ($x=1;$x<15;$x++) {
    $i=3*($y*16+$x);
    $bx=$crop ? (int)round(1+13*$x/15) : $x+$dx;
    $by=$crop ? (int)round(1+13*$y/15) : $y+$dy;
    $j=3*($by*16+$bx);
    $diff=abs(ord($a[$i])-ord($b[$j]))+abs(ord($a[$i+1])-ord($b[$j+1]))+abs(ord($a[$i+2])-ord($b[$j+2]));
    $sum+=min(90,$diff);
    if ($diff>82) $large++;
    if (min(ord($a[$i]),ord($a[$i+1]),ord($a[$i+2]))<205 && min(ord($b[$j]),ord($b[$j+1]),ord($b[$j+2]))<205) $detail++;
    if ($large>10 || $sum>3400) return false;
  }
  return $detail>=22 || (!$dx && !$dy && !$crop && $sum<600);
}

function gallery_local_signature(array $row): ?string {
  $file=uploads_dir().'/'.basename($row['file']).'-400.'.basename($row['ext']);
  $bytes=is_file($file) && filesize($file)<6000000 ? file_get_contents($file) : false;
  return $bytes ? gallery_image_signature($bytes) : null;
}

function product_gallery_sources(array $photos): array {
  $hasWildberries=false;
  $preferred=[];
  foreach ($photos as $photo) {
    $row=isset($photo['file']) ? $photo : photo_row($photo['id']);
    if (!$row) continue;
    if (($row['ext'] ?? '')!=='cdn') {
      $preferred[]=$photo;
      continue;
    }
    $host=strtolower((string)parse_url($row['file'],PHP_URL_HOST));
    if (preg_match('~(?:^|\.)(?:wbbasket\.ru|wb\.ru|wbcontent\.net|wb-basket\.ru)$~D',$host)) {
      $preferred[]=$photo;
      $hasWildberries=true;
    }
  }
  return $hasWildberries ? $preferred : $photos;
}

/** Снимки каталога загружаются пачками, без N+1 запросов в разделе Авито. */
function gallery_fingerprints_for_products(array $products): array {
  $ids=[]; foreach($products as $p) foreach($p['photos']??[] as $ph) if((int)($ph['id']??0)>0) $ids[(int)$ph['id']]=true;
  return gallery_fingerprints(array_keys($ids));
}
function gallery_fingerprints(array $ids): array {
  $out=[]; $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
  foreach(array_chunk($ids,800) as $chunk) $out+=array_column(q_all('SELECT photo_id,signature FROM photo_fingerprints WHERE photo_id IN ('.implode(',',$chunk).')'),'signature','photo_id');
  return $out;
}
/** Для редактирования оставляем все разные ракурсы, для витрины — прежний приоритет WB. */
function product_gallery_unique(array $photos, ?array $fingerprints=null, bool $preferWb=true): array {
  if($preferWb) $photos=product_gallery_sources($photos);
  if (!$photos) return [];
  $bulk=$fingerprints!==null;
  $fingerprints??=gallery_fingerprints(array_column($photos,'id'));
  $kept=$seen=$signatures=[];
  foreach ($photos as $photo) {
    $id=(int)($photo['id']??0); if($id<=0)continue;
    $row=isset($photo['file']) ? $photo : photo_row($id);
    if (!$row) continue;
    $key=($row['ext']??'').':'.($row['file']??'');
    if (($row['ext']??'')==='cdn') { if(!mp_photo_url_ok($row['file']))continue; $key=implode(':',mp_photo_identity($row['file'])); }
    if(isset($seen['id:'.$id])||isset($seen['src:'.$key]))continue;
    $signature=$fingerprints[$id]??'';
    // Без загрузок с CDN в запросе страницы. Старые локальные снимки сравниваем по сохранённому отпечатку либо на витрине локально.
    if($signature===''&&!$bulk&&($row['ext']??'')!=='cdn') $signature=gallery_local_signature($row)??'';
    if($signature!=='') foreach($signatures as $prior) if(gallery_matches_saved_duplicate($signature,$prior)||($preferWb&&gallery_images_match($signature,$prior)))continue 2;
    $seen['id:'.$id]=true;$seen['src:'.$key]=true;
    if($signature!=='')$signatures[]=$signature;
    $kept[]=$photo;
  }
  return $kept;
}
