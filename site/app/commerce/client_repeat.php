<?php
if(!defined('AVTOM'))exit;

$againRows=$againRows??[];
$previous=array_column($values['items']??[],'qty','id');
$isSaved=isset($values['items']);$isRetry=($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['task']??'')==='quote';
?>
<div class="cm-row"><h2>Повтор заказа №<?= $repeat ?></h2><a href="/account/orders?id=<?= $repeat ?>">Исходный заказ</a></div>
<p>Выберите товары заново по текущим ценам. Скидки и бонусы прежнего заказа не переносятся. Корзина останется без изменений.</p>
<?php foreach($againRows as $item): $key=$item['id']; ?>
<div class="cm-row cm-repeat-item">
<?php if($item['available']):
$againOn=$isRetry?isset($_POST['again'][$key]):(!$isSaved||isset($previous[$key]));
$asked=$isRetry?($_POST['pieces'][$key]??null):($previous[$key]??null);
$amount=is_scalar($asked)?(int)$asked:$item['qty'];
?>
<div>
<?= cm_check('again['.$key.']',$item['title'],$againOn) ?>
<small><?= h($item['sku']) ?> · было <?= cm_rub($item['was']) ?> за шт.</small>
<?php if($amount>$item['available']): ?><small>Количество уменьшено до доступного. Проверьте перед оформлением.</small><?php endif ?>
</div>
<strong><?= cm_rub($item['price']) ?> за шт.</strong>
<?= cm_field('pieces['.$key.']','Количество, шт.',min(max(1,$amount),$item['available']),'number',false,'min="1" max="'.$item['available'].'"') ?>
<?php else: ?>
<div><strong><?= h($item['title']) ?></strong><small><?= h($item['sku']) ?> · сейчас недоступно</small></div>
<?php endif ?>
</div>
<?php endforeach ?>
