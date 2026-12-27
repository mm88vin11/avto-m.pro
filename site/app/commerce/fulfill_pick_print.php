<?php
if(!defined('AVTOM'))exit;
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Подбор №<?= $id ?></title>
<link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>"><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>">
<script src="<?= asset('js/commerce.js') ?>" defer></script>
<style>
@media print {
    .cm .no-print{display:none!important}
    main.cm section,.cm .cm-row{break-inside:avoid}
    main.cm{font-size:11pt;line-height:1.15}
    main.cm .cm-row{gap:6px;padding:4px 0;margin:0}
    main.cm h1{font-size:17pt}
    main.cm h2{font-size:14pt}
    main.cm small{font-size:10pt}
}
</style></head>
<body class="adm"><main class="cm cm-sheet">
<div class="cm-row no-print"><button type="button" class="cm-button cm-primary" data-print>Распечатать</button><a href="<?= cm_pick_url($id) ?>">К подбору</a></div>
<h1>Лист подбора №<?= $id ?></h1>
<p><?= cm_time(time()) ?> · версия <?= $data['batch']['revision'] ?> · <?= h($data['batch']['actor']) ?></p>
<p>Заказов <?= count($data['orders']) ?> · собрано <?= $data['picked'] ?> из <?= $data['qty'] ?> шт.</p>
<h2>Сводка по артикулам</h2>
<div><?php foreach($data['totals'] as $r): ?>
<div class="cm-row"><div><strong><?= h($r['sku']) ?></strong> · <?= h($r['title']) ?><small><?= h(implode(', ',$r['codes'])) ?></small></div>
<span>Нужно <?= $r['qty'] ?> шт.</span><b>Осталось <?= $r['qty']-$r['picked'] ?> шт.</b></div>
<?php endforeach ?></div>
<?php foreach($data['orders'] as $sale=>$o): ?>
<section><h2>Заказ №<?= $sale ?> · <?= CM_MARKETS[$o['market']] ?><?= $o['market']==='site'?'':' · '.h($o['remote']) ?></h2>
<?php if(isset($o['origin'])): ?><p><?= h($o['origin']) ?></p><?php endif ?>
<?= cm_dispatch_barcode($sale) ?>
<?php foreach($data['groups'] as $g): if($g['sale']!==$sale)continue; ?>
<div class="cm-row"><div><strong><?= h($g['sku']) ?></strong><small><?= h($g['title']) ?></small><?= cm_package_note($g['lines'][0]['id'],$g['qty']) ?></div>
<b><?= $g['picked']===$g['qty']?'Собрано':'Проверено' ?> <?= $g['picked'] ?> из <?= $g['qty'] ?> шт.</b><span>Сверил __________</span></div>
<?php endforeach ?>
</section>
<?php endforeach ?>
<p>Сотрудник ____________________ Дата __________</p>
<div class="no-print">
<?= cm_form('fulfill_pick_printed',compact('id','proof')+['stamp'=>$data['stamp']],'cm-stack',cm_pick_url($id))
    .(q_val("SELECT 1 FROM cm_pick_action WHERE batch=? AND kind='print' LIMIT 1",[$id])?cm_field('reason','Причина повторной печати','','text',true,'minlength="4" maxlength="200"'):'')
    .cm_check('confirm','Проверил бумажный лист для всех заказов группы',false,true).cm_end('Подтвердить печать',false) ?>
</div></main></body></html>
