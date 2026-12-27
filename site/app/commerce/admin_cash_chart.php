<?php
if(!defined('AVTOM'))exit;

$dates=array_values($fc['timeline']);
$values=array_merge([$fc['reserve'],0],array_column($dates,'low'),array_column($dates,'base'),array_column($dates,'stress'));
$lo=min($values);$hi=max($values);
if($lo===$hi)return;
$y=static fn($n)=>round(145-130*($n-$lo)/($hi-$lo),2);
$dx=800/count($dates);
$paths=['base'=>'','stress'=>'','low'=>''];$markers=[];
foreach($dates as $i=>$v){
    $x=round($dx*$i,2);
    $right=round($dx*($i+1),2);
    foreach($paths as $key=>&$d)$d.=($i?'V':'M0 ').$y($v[$key]).'H'.$right;
    unset($d);
    $markers[]=['x'=>round(($x+$right)/2,2),'label'=>date('d.m.Y',$v['day']),
        'end'=>cm_rub($v['stress']),'min'=>cm_rub($v['low']),'out'=>cm_rub($v['out']),'in'=>cm_rub($v['scenario'])];
}
$index=array_search($fc['lowDay'],array_column($dates,'day'),true);
$focus=$markers[$index];
?>
<figure class="biz-cash-chart" data-cash-chart>
<figcaption><b>Остаток по дням</b> <span>Резерв <?= cm_rub($fc['reserve']) ?></span></figcaption>
<svg viewBox="0 0 800 160" preserveAspectRatio="none" aria-hidden="true" focusable="false">
<rect x="0" y="<?= $y($fc['reserve']) ?>" width="800" height="<?= 160-$y($fc['reserve']) ?>"/>
<line x1="0" x2="800" y1="<?= $y($fc['reserve']) ?>" y2="<?= $y($fc['reserve']) ?>" class="cash-reserve"/>
<path class="cash-low" d="<?= $paths['low'] ?>"/>
<path class="cash-close" d="<?= $paths['stress'] ?>"/>
<line data-cash-rule x1="<?= $focus['x'] ?>" x2="<?= $focus['x'] ?>" y1="0" y2="160"/>
</svg>
<label><span class="biz-cash-days"><span><?= date('d.m',$fc['today']) ?></span><b data-cash-label><?= $focus['label'] ?></b><span><?= date('d.m',$fc['last']) ?></span></span>
<input type="range" min="0" max="<?= count($dates)-1 ?>" value="<?= $index ?>" data-cash-marker="<?= h(cm_json($markers)) ?>" aria-valuetext="<?= $focus['label'] ?>" aria-label="Дата для проверки остатка"></label>
<output aria-live="polite">
<span>К оплате <b data-cash-out><?= $focus['out'] ?></b></span>
<span class="cash-low">До поступлений <b data-cash-min><?= $focus['min'] ?></b></span>
<span>Поступит <b data-cash-in><?= $focus['in'] ?></b></span>
<span class="cash-close">В конце дня <b data-cash-end><?= $focus['end'] ?></b></span>
</output>
</figure>
