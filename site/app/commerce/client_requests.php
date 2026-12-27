<?php
if(!defined('AVTOM'))exit;
try{
$id=cm_int($_GET['id']??0,0,2147483647);
if(!$id):
    $page=cm_int($_GET['page']??1,1,2147483647);
    $offset=($page-1)*20;
    $rows=q_all("SELECT * FROM cm_request WHERE customer=? ORDER BY updated DESC,id DESC LIMIT 21 OFFSET $offset",[$cid]);
    $issues=cm_supply_list_issues($rows);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Мои запросы поставки</h2><a href="/catalog">Найти детали</a></div>
<?php if(!$rows): ?>
<p>Найдите деталь по артикулу и запросите поставку из предложения поставщика. Здесь появятся ответ магазина и срок поставки.</p>
<?php endif ?>
<?php foreach(array_slice($rows,0,20) as $r): $issue=$issues[$r['id']]; ?>
<div class="cm-row">
<div><a href="?id=<?= $r['id'] ?>">№<?= $r['id'] ?> · <?= h($r['brand'].' '.$r['sku']) ?></a><small><?= h($r['title']) ?></small></div>
<div><strong><?= $issue?'Нужно уточнение':CM_SUPPLY_STATE[$r['state']] ?></strong><small><?= $issue?:cm_supply_deadline($r)?:cm_time($r['updated']) ?></small></div>
<span><?= $r['qty'] ?> шт. · <?= cm_rub($r['qty']*($r['agreed']??$r['price'])) ?></span>
<a class="cm-button" href="?id=<?= $r['id'] ?>" aria-label="Условия запроса №<?= $r['id'] ?>">Подробнее</a>
</div>
<?php endforeach ?>
<?php if($page>1||count($rows)>20): ?>
<nav class="cm-row" aria-label="Страницы запросов">
<?php if($page>1): ?><a href="?page=<?= $page-1 ?>">Назад</a><?php endif ?>
<?php if(count($rows)>20): ?><a href="?page=<?= $page+1 ?>">Следующие запросы</a><?php endif ?>
</nav>
<?php endif ?>
</section>
<?php return;endif;
$r=cm_supply_get($id,$cid);
$fields=['id'=>$id,'rev'=>$r['revision']];
$items=$r['state']==='ready'?cm_supply_items([$r]):[];
$issue=cm_supply_problem($r,$items);
$message=q_val('SELECT message FROM cm_request_history WHERE request=? AND internal=0 ORDER BY revision DESC LIMIT 1',[$id]);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Запрос №<?= $id ?> · <?= h($r['brand'].' '.$r['sku']) ?></h2><a href="/account/requests">Все запросы</a></div>
<div class="cm-row"><div><strong><?= h($r['title']) ?></strong><small><?= cm_time($r['created']) ?> · <?= $r['qty'] ?> шт. по <?= cm_rub($r['price']) ?><?= $r['days']===null?'':' · первоначальный срок '.$r['days'].' дн.' ?></small></div></div>
<?php if($issue): ?>
<p role="status" class="cm-warning"><?= $issue ?></p>
<?= cm_form('supply_refresh',$fields,'cm-actions').cm_end('Запросить новые условия') ?>
<?php else: ?>
<div class="cm-row"><div><h3><?= CM_SUPPLY_STATE[$r['state']] ?></h3><small><?= cm_supply_deadline($r) ?></small></div>
<?php if(in_array($r['state'],['ready','confirmed'],true)): ?>
<div><strong class="cm-price"><?= cm_rub($r['qty']*$r['agreed']) ?></strong><small><?= $r['qty'] ?> шт. по <?= cm_rub($r['agreed']) ?> без доставки</small></div>
<?php endif ?></div>
<?php if($message): ?><p><?= nl2br(h($message)) ?></p><?php endif ?>
<?php if($r['state']==='ready'): $card=$items[$r['id']]; ?>
<div class="cm-row"><a href="<?= h(product_url($card)) ?>"><?= h($card['name']) ?></a><span><?= h($card['brand'].' · '.$card['sku']) ?></span></div>
<p>Согласованная цена действует при оформлении из этого запроса. Товар остаётся в продаже до заказа. Перед покупкой мы снова проверим наличие и цену.</p>
<div class="cm-actions"><a class="cm-button cm-primary" href="/checkout?buy=<?= $r['product'] ?>&amp;supply=<?= $id ?>.<?= $r['revision'] ?>">Перейти к оформлению</a></div>
<?php elseif($r['sale']): ?>
<div class="cm-actions"><a class="cm-button" href="/account/orders">Мои заказы</a></div>
<?php elseif($r['state']==='confirmed'): ?>
<p>Когда магазин примет товар на склад, здесь появится предложение для покупки. Сейчас ничего оплачивать не нужно.</p>
<?php elseif(in_array($r['state'],['new','review'],true)): ?>
<p>Магазин проверит цену и наличие. Запрос не резервирует товар.</p>
<?php endif;endif ?>
<?php cm_supply_history($r) ?>
<?php if(in_array($r['state'],CM_SUPPLY_ACTIVE,true)): ?>
<details><summary>Отказаться от поставки</summary>
<?= cm_form('supply_decline',$fields,'cm-stack').cm_field('message','Причина отказа, если хотите сообщить','','text',false,'maxlength="400"')
    .cm_check('confirm','Закрыть запрос №'.$id.' без покупки',false,true).cm_end('Подтвердить отказ',false) ?>
</details>
<?php endif ?>
</section>
<?php }catch(Throwable $e){ ?>
<p role="alert" class="cm-warning"><?= h(cm_safe($e)) ?></p><a href="/account/requests">Все запросы</a>
<?php } ?>
