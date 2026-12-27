<?php
if(!defined('AVTOM')||!is_owner())return;
require_once APP_DIR.'/commerce/core.php';
// Render outside the gallery's sortable container. Do not add inputs to the product editor.
(static function(int $pid):void{
    $bundle=cm_media_bundle($pid);
    $link=cm_page('cards').'?'.http_build_query(['sku'=>cm_item($pid)['sku']]+($bundle?['draft'=>$bundle['draft']]:[]));
    if(!$bundle){
        echo '<p class="a-hint"><a href="'.h($link).'" target="_blank" rel="noopener">Подготовить слайды для площадок</a> по сохранённым фотографиям товара.</p>';
        return;
    }
    echo '<aside class="a-section" data-studio-bundle><h3>Слайды для площадок · версия №'.$bundle['draft'].'</h3>';
    try{
        $rows=cm_media_checked($bundle);
        foreach($rows as $asset){
            $url=$link.'&staged='.rawurlencode($asset['filename']);
            echo '<a href="'.h($url).'" target="_blank" rel="noopener"><img width="84" height="112" loading="lazy" src="'.h($url).'" alt="Слайд '.($asset['position']+1).'"></a> ';
        }
        echo '<p class="a-hint">Набор хранится отдельно от галереи. Для фото сайта нужны открытые ссылки, поэтому в черновик витрины слайды не добавляются.</p>';
    }catch(DomainException $e){echo '<p class="a-hint">'.h($e->getMessage()).'</p>';}
    echo '<a href="'.h($link).'#media-set" target="_blank" rel="noopener">Открыть набор и скачать ZIP</a></aside>';
})((int)$id);
