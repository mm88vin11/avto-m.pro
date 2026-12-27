<?php
if(!defined('AVTOM'))exit;

// Rendering always starts with a clean canvas. Never segment, crop, recolor or
// redraw a component. White photo wells keep both studio backdrops and transparent images usable.
function cm_studio_read(string $path):GdImage {
    $size=@getimagesize($path);
    cm_require($size&&in_array($size[2],[IMAGETYPE_JPEG,IMAGETYPE_WEBP,IMAGETYPE_PNG],true)&&
        min($size[0],$size[1])>0&&$size[0]*$size[1]<=16000000&&filesize($path)<=16*1024*1024,
        'Выберите исправное фото JPEG, PNG или WebP до 16 Мп и 16 МБ.');
    $img=@imagecreatefromstring(file_get_contents($path));
    cm_require($img,'Проверьте исходную фотографию и поддержку её формата в GD.');
    return $img;
}
function cm_studio_jpeg(GdImage $canvas,int $quality):string {
    ob_start();
    try{
        cm_require(imagejpeg($canvas,null,$quality),'Не удалось собрать JPEG. Проверьте GD.');
        return ob_get_contents();
    }finally{ob_end_clean();}
}
function cm_studio_contain(GdImage $canvas,GdImage $img,int $x,int $y,int $w,int $h,float $upscale=2.0):void {
    $iw=imagesx($img);$ih=imagesy($img);
    $scale=min($upscale,$w/$iw,$h/$ih);
    $tw=max(1,(int)round($iw*$scale));$th=max(1,(int)round($ih*$scale));
    cm_require(imagecopyresampled($canvas,$img,$x+intdiv($w-$tw,2),$y+intdiv($h-$th,2),0,0,$tw,$th,$iw,$ih),
        'Не удалось разместить снимок. Проверьте исходную фотографию.');
}
function cm_studio_preview(string $path):string {
    $im=imagecreatetruecolor(512,512);
    imagefill($im,0,0,0xffffff);
    cm_studio_contain($im,cm_studio_read($path),0,0,512,512,1.0);
    return cm_studio_jpeg($im,87);
}
function cm_studio_text(GdImage $im,string $font,string $text,int $color,array $rect,int $maximum,bool $center=false):void {
    [$x,$y,$width,$height]=$rect;
    $low=13;$high=$maximum;$fit=null;
    while($low<=$high){
        $size=intdiv($low+$high,2);
        $lines=cm_lines($text,$font,$size,$width-12);
        $step=(int)ceil(1.65*$size);
        if($lines&&count($lines)*$step<=$height){
            $fit=[$lines,$size,$step];$low=$size+1;
        }else $high=$size-1;
    }
    cm_require($fit,'Текст не помещается на слайд. Сократите его или смените макет.');
    [$lines,$size,$step]=$fit;
    $dy=$y+intdiv($height-count($lines)*$step,2);
    foreach($lines as $line){
        $box=imagettfbbox($size,0,$font,$line);
        $dx=$x-$box[0]+($center?intdiv($width-($box[2]-$box[0]),2):0);
        $baseline=$dy+(int)round($step*0.76);
        cm_require($dx+$box[2]<=$x+$width&&$baseline+$box[1]<=$y+$height&&$baseline+$box[7]>=$y,
            'Сократите текст, чтобы он поместился целиком.');
        imagettftext($im,$size,0,$dx,$baseline,$color,$font,$line);
        $dy+=$step;
    }
}
function cm_studio_stripes(GdImage $im,int $x,int $y,int $h,int $color):void {
    $slant=(int)round($h*0.56);
    for($k=0;$k<3;$k++,$x+=34)
        imagefilledpolygon($im,[$x,$y+$h,$x+$slant,$y,$x+$slant+21,$y,$x+21,$y+$h],$color);
}
function cm_studio_header(GdImage $im,string $font,bool $dark,string $brand,int $index,int $total,int $ink,int $accent):void {
    $color=$dark?0xffffff:$ink;
    if($brand==='logo'){
        $logo=WEB_DIR.'/assets/img/'.($dark?'logo-white.webp':'logo@2x.webp');
        if(function_exists('imagecreatefromwebp')&&is_file($logo)){
            cm_studio_contain($im,cm_studio_read($logo),61,42,244,76);
        }else imagettftext($im,30,0,66,92,$color,$font,'AVTO-M');
    }else cm_studio_stripes($im,64,58,42,$dark?0xffffff:$accent);
    $start=1016-($total*35-8);
    imagettftext($im,20,0,$start-135,90,$color,$font,sprintf('%02d / %02d',$index,$total));
    for($i=0;$i<$total;$i++){
        $x=$start+$i*35;
        imagefilledrectangle($im,$x,77,$x+26,84,$i===$index-1?($dark?0xffffff:$accent):($dark?0x6782a8:0xd3e1f2));
    }
}
function cm_studio_render(array $slide,string $photo,int $index,int $total):string {
    $font=WEB_DIR.'/assets/fonts/Onest-SemiBold.ttf';
    cm_require(function_exists('imagettftext')&&is_file($font),'Для макетов нужны GD и шрифт Onest.');
    $layout=cm_studio_option($slide['layout']??'banner',CM_STUDIO_LAYOUTS);
    $tone=cm_studio_option($slide['tone']??'navy',CM_STUDIO_TONES);
    $branding=cm_studio_option($slide['brand']??'logo',CM_STUDIO_BRAND);
    [$dark,$accent,$pale,$tint]=match($tone){
        'navy'=>[0x0a2049,0x095bff,0xaed3ff,0xeef4ff],
        'royal'=>[0x0543bc,0x0052da,0xd0ecff,0xe9f5ff],
        'steel'=>[0x182b3c,0x00729e,0x9ddfff,0xeaf4f8],
    };
    $white=0xffffff;$ink=0x0b2040;
    $im=imagecreatetruecolor(1080,1440);
    imageantialias($im,true);
    $darkHeader=in_array($layout,['frame','angle','plate'],true);
    imagefill($im,0,0,$darkHeader?$dark:$white);
    cm_studio_header($im,$font,$darkHeader,$branding,$index,$total,$ink,$accent);
    if(!empty($slide['sku'])&&$slide['value']!==$slide['sku'])
        cm_studio_text($im,$font,$slide['sku'],$darkHeader?$pale:$accent,[327,47,292,66],21,true);
    $head=$accent;$value=$ink;$center=false;
    switch($layout){
        case 'hero':
            $titleRect=[66,162,948,78];$textRect=[63,254,954,260];$well=[47,555,986,784];
            imagefilledrectangle($im,64,142,1015,144,0xd7e2f2);
            imagefilledpolygon($im,[0,1372,598,1372,558,1440,0,1440],$dark);
            imagefilledpolygon($im,[701,1372,1080,1372,1080,1440,661,1440],$accent);
            cm_studio_stripes($im,570,1372,68,$accent);
            break;
        case 'banner':
            $well=[45,152,990,747];$titleRect=[64,988,952,84];$textRect=[62,1094,956,282];
            imagefilledrectangle($im,0,933,1079,1439,$dark);
            imagefilledpolygon($im,[0,923,763,923,756,937,0,937],$accent);
            imagefilledpolygon($im,[771,923,1080,923,1080,937,764,937],$pale);
            $head=$pale;$value=$white;
            break;
        case 'frame':
            imagefilledrectangle($im,48,155,1031,924,$white);
            imagefilledrectangle($im,48,925,224,937,$pale);
            $well=[72,179,936,721];$titleRect=[55,985,969,90];$textRect=[53,1097,973,279];
            $head=$pale;$value=$white;
            break;
        case 'angle':
            $titleRect=[65,164,950,82];$textRect=[62,267,956,262];$well=[45,682,990,707];
            imagefilledpolygon($im,[0,636,1080,543,1080,1440,0,1440],$white);
            imagefilledpolygon($im,[0,607,393,573,357,606,0,636],$pale);
            $head=$pale;$value=$white;
            break;
        case 'spec':
            $well=[48,164,984,722];$titleRect=[98,980,886,84];$textRect=[96,1076,890,260];
            imagefilledrectangle($im,46,918,1033,1387,$tint);
            imagefilledrectangle($im,46,918,58,1387,$accent);
            break;
        case 'plate':
            $titleRect=[69,163,942,84];$textRect=[66,262,948,257];$well=[54,610,972,760];
            imagefilledrectangle($im,0,560,1079,1397,$white);
            imagefilledpolygon($im,[418,554,662,554,631,579,449,579],$dark);
            $head=$pale;$value=$white;$center=true;
            break;
        case 'center':
            $titleRect=[65,156,950,96];$textRect=[58,1084,964,283];$well=[45,291,990,729];
            imagefilledrectangle($im,425,264,655,271,$accent);
            imagefilledrectangle($im,0,1059,1079,1439,$tint);
            imagefilledrectangle($im,0,1421,1079,1439,$dark);
            $center=true;
            break;
    }
    cm_studio_contain($im,cm_studio_read($photo),...$well);
    cm_studio_text($im,$font,$slide['title'],$head,$titleRect,32,$center);
    cm_studio_text($im,$font,$slide['value'],$value,$textRect,73,$center);
    return cm_studio_jpeg($im,97);
}
