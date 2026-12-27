<?php
if (!defined('AVTOM')) exit;
$part=cm_int($_GET['part']??1,1,2147483647);
$receipt=cm_dispatch_ticket_state($sale,$format,$part);
$ticket=cm_dispatch_issue($receipt,$actor);
$pages=$receipt['pages'];
private_headers();
$lines=cm_dispatch_lines($id);
$range=static fn($n)=>h(cm_dispatch_url($id).'&print='.$format.'&part='.$n);
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= CM_DISPATCH_DOC[$format] ?> · заказ №<?= $id ?></title>
<link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>"><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>">
<script src="<?= asset('js/commerce.js') ?>" defer></script>
<style>
<?php if($format==='item'): ?>
@page { size:58mm 40mm; margin:0 }
<?php endif ?>
@media print{
 .cm .no-print{display:none!important}
 main.cm.cm-sheet{display:block;padding:0;margin:0}
 main.cm .cm-tag{box-sizing:border-box;break-inside:avoid;padding:1.5mm;height:39mm;min-height:39mm;border:none;font-size:8pt;line-height:1.12}
 main.cm .cm-tag:last-child{page-break-after:auto}
 main.cm .cm-tag :is(h2,p,small,b){display:block;font-size:8pt;line-height:1.12;margin:0;color:black}
 main.cm .cm-tag h2{font-size:10pt;word-break:break-all;margin:.6mm 0}
 main.cm .cm-tag p{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 main.cm .cm-tag h2[data-medium]{font-size:8pt}
 main.cm .cm-tag h2[data-long]{font-size:7pt}
 main.cm .cm-tag h2[data-long]+p{display:none}
 main.cm .cm-tag svg{display:block;height:9mm;margin:.5mm 0}
}
</style></head>
<body class="adm"><main class="cm cm-sheet">
<section class="cm-stack no-print">
<div class="cm-row"><button type="button" class="cm-button cm-primary" data-print>Распечатать</button><a href="<?= cm_dispatch_url($id) ?>">К заказу</a></div>
<?php if($pages>1): ?>
<div class="cm-actions"><strong>Часть <?= $part ?> из <?= $pages ?></strong>
<?php if($part>1): ?><a href="<?= $range($part-1) ?>">Предыдущая часть</a><?php endif ?>
<?php if($part<$pages): ?><a href="<?= $range($part+1) ?>">Следующая часть</a><?php endif ?></div>
<small>Подтвердите каждую часть отдельно. В одной части до <?= CM_DISPATCH_LIMIT ?> наклеек.</small>
<?php endif ?>
<?= cm_dispatch_ack($receipt,$ticket) ?>
</section>
<?php if($format==='pick'): ?><h1>Лист подбора №<?= $id ?></h1><strong><?= CM_MARKETS[$sale['market']] ?> · <?= cm_time($sale['created']) ?></strong>
<?= cm_dispatch_barcode($id) ?>
<p><?= h(cm_destination($sale)) ?> · <?= CM_STATE[$sale['state']] ?></p>
<?php if($sale['recipient']): ?><p>Получатель · <?= h($sale['recipient'].' · '.$sale['phone']) ?></p><?php endif ?>
<?php if($sale['market']!=='site'): $route=cm_dispatch_route($sale); ?>
<p><?= h(cm_dispatch_origin($sale,$route)) ?> · <?= h($sale['remote']) ?><?= $route['verified']?'':' · проверьте склад' ?></p>
<?php endif ?>
<p><?= count($lines) ?> поз. · <?= array_sum(array_column($lines,'qty')) ?> шт. · <?= CM_PAY[$sale['payment']] ?></p>
<?php foreach($lines as $l): ?><div class="cm-row"><?= cm_check('item',$l['sku'].' · '.$l['title'],$l['picked']===$l['qty']) ?><b><?= $l['qty'] ?> шт.</b><?= cm_package_note($l['id'],$l['qty']) ?></div><?php endforeach ?>
<p>Собрал ______________________ Дата ______________</p>
<p>Проверил ____________________ Дата ______________</p>
<?php else:
$skip=($part-1)*CM_DISPATCH_LIMIT;$left=CM_DISPATCH_LIMIT;
// An offer split into different kopeck prices is still one physical SKU.
$labels=[];
foreach($lines as $l){
    $key=$l['product'].':'.$l['sku'];
    $labels[$key]??=['qty'=>0]+$l;
    $labels[$key]['qty']+=$l['qty'];
}
foreach($labels as $l):
    if($skip>=$l['qty']){$skip-=$l['qty'];continue;}
    for($i=$skip+1;$i<=$l['qty']&&$left;$i++,$left--): ?>
<div class="cm-tag"><b>AVTO-M · №<?= $id ?></b><h2<?= mb_strlen($l['sku'])>32?' data-long':(mb_strlen($l['sku'])>16?' data-medium':'') ?>><?= h($l['sku']) ?></h2><p><?= h($l['title']) ?></p>
<small><?= $i ?> из <?= $l['qty'] ?></small><?= cm_dispatch_barcode($id) ?></div>
<?php endfor;$skip=0;if(!$left)break;endforeach;endif ?></main></body></html>
