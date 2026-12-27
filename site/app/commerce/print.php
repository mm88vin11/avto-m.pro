<?php
if (!defined('AVTOM')) exit;

private_headers();
$lines=q_all('SELECT * FROM cm_line WHERE sale=?',[$id]);
?><!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Заказ №<?= $id ?></title><link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>"><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>">
<script src="<?= asset('js/commerce.js') ?>" defer></script>
<body class="adm"><main class="cm cm-sheet"><button class="cm-button no-print" data-print>Распечатать</button>
<?php if($format==='pick'): ?><h1>Лист подбора №<?= $id ?></h1><strong><?= CM_MARKETS[$sale['market']] ?> · <?= cm_time($sale['created']) ?></strong>
<p><?= h(cm_destination($sale)) ?> · <?= CM_STATE[$sale['state']] ?></p>
<?php if($sale['recipient']): ?><p>Получатель · <?= h($sale['recipient'].' · '.$sale['phone']) ?></p><?php endif ?>
<?php if($sale['market']!=='site'): ?><p>Номер площадки · <?= h($sale['remote']) ?></p><?php endif ?>
<p><?= count($lines) ?> поз. · <?= array_sum(array_column($lines,'qty')) ?> шт. · <?= CM_PAY[$sale['payment']] ?></p>
<?php foreach($lines as $l): ?><div class="cm-row"><?= cm_check('item',$l['sku'].' · '.$l['title'],$l['picked']===$l['qty']) ?><b><?= $l['qty'] ?> шт.</b><?= cm_package_note($l['id'],$l['qty']) ?></div><?php endforeach ?>
<p>Собрал ______________________ Дата ______________</p>
<p>Проверил ____________________ Дата ______________</p>
<?php else: foreach($lines as $l): for($i=1;$i<=min(500,$l['qty']);$i++): ?>
<div class="cm-tag"><b>AVTO-M · №<?= $id ?></b><h2><?= h($l['sku']) ?></h2><p><?= h($l['title']) ?></p><small><?= $i ?> из <?= $l['qty'] ?></small></div>
<?php endfor;endforeach;endif ?></main></body></html>
