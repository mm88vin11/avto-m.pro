<?php
if(!defined('AVTOM'))exit;
$owner=is_owner();
if(!$id):
    cm_wh_register();
    $states=[''=>'Все запросы','open'=>'В работе','late'=>'Срок прошёл или изменился остаток']+CM_SUPPLY_STATE;
    $state=cm_text($_GET['state']??'',32,true);
    $q=cm_text($_GET['q']??'',100,true);
    cm_require(isset($states[$state]),'Проверьте состояние запроса.');
    $now=time();
    $open="r.state IN ('new','review','confirmed','ready')";
    $late="((r.state='confirmed' AND r.expected<=$now) OR (r.state='ready' AND
        (r.expires<=$now OR NOT EXISTS(SELECT 1 FROM cm_stock t WHERE t.product=r.product AND t.revision=r.stock_revision))))";
    $args=[];
    $sql="SELECT r.*,c.name client,c.email FROM cm_request r LEFT JOIN cm_customer c ON c.id=r.customer WHERE ";
    $sql.=match($state){''=>'1=1','open'=>$open,'late'=>$late,default=>'r.state=?'};
    if(!in_array($state,['','open','late'],true))$args[]=$state;
    if($q!==''){
        $sql.=" AND (r.id=? OR instr(wh_upper(r.sku||' '||r.brand||' '||r.title||' '||COALESCE(c.name,'')||' '||COALESCE(c.email,'')),?)>0)";
        array_push($args,$q,mb_strtoupper($q));
    }
    $totals=q_one("SELECT count(*) active,COALESCE(sum(r.qty*coalesce(r.agreed,r.price)),0) amount,
        count(*) FILTER(WHERE r.state='new') fresh,count(*) FILTER(WHERE $late) late FROM cm_request r WHERE $open");
    $page=cm_wh_page($sql,$args,"CASE WHEN $late THEN 0 WHEN r.state='new' THEN 1 WHEN $open THEN 2 ELSE 3 END,
        CASE WHEN $open THEN r.updated ELSE -r.updated END,r.id DESC",$_GET+['size'=>25]);
    $issues=cm_supply_list_issues($page['rows']);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Запросы покупателей · <?= $page['total'] ?></h2>
<?php if($owner): ?><div class="cm-actions"><a href="/admin/commerce/suppliers">Поставщики</a><a href="/admin/commerce/purchase">Закупки</a></div><?php endif ?></div>
<div class="cm-row"><a href="?state=new">Без ответа · <?= $totals['fresh'] ?></a>
<a href="?state=late">Сверить сроки и остатки · <?= $totals['late'] ?></a>
<a href="?state=open">В работе · <?= $totals['active'] ?> на <?= cm_rub($totals['amount']) ?></a></div>
<form method="get" class="cm-grid">
<?= cm_field('q','Номер, артикул или покупатель',$q,'search',false,'maxlength="100"').cm_select('state','Состояние',$states,$state).cm_wh_size($page) ?>
<div class="cm-actions"><?= cm_button('Найти') ?><a href="/admin/commerce/requests">Сбросить</a></div>
</form>
<?php if($page['rows']): ?>
<table class="wh-table"><thead><tr><th>Запрос</th><th>Покупатель</th><th>Товар</th><th>Количество и сумма</th><th>Состояние</th></tr></thead><tbody>
<?php foreach($page['rows'] as $r): $issue=$issues[$r['id']]; ?>
<tr>
<td data-title="Запрос"><div><a href="?id=<?= $r['id'] ?>">№<?= $r['id'] ?></a><small><?= cm_time($r['created']) ?></small></div></td>
<td data-title="Покупатель"><div><?= h($r['client']) ?><small><?= h($r['email']) ?></small></div></td>
<td data-title="Товар"><div><a href="?id=<?= $r['id'] ?>"><?= h($r['brand'].' '.$r['sku']) ?></a><small><?= h($r['title']) ?></small></div></td>
<td data-title="Сумма"><div><b><?= cm_rub($r['qty']*($r['agreed']??$r['price'])) ?></b><small><?= $r['qty'] ?> шт.</small></div></td>
<td data-title="Состояние"><div><b><?= $issue?'Нужно уточнение':CM_SUPPLY_STATE[$r['state']] ?></b>
<small><?= cm_supply_deadline($r)?:cm_time($r['updated']) ?></small></div></td>
</tr>
<?php endforeach ?>
</tbody></table>
<?php endif;cm_wh_pager('requests',compact('state','q'),$page) ?>
</section>
<?php return;endif;
$r=cm_supply_get($id);
$contact=q_one("SELECT name,email,phone FROM cm_customer WHERE id=?",[$r['customer']]);
$fields=['id'=>$id,'rev'=>$r['revision']];
$active=in_array($r['state'],CM_SUPPLY_ACTIVE,true);
$waiting=in_array($r['state'],['new','review'],true);
$issue=cm_supply_problem($r);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Запрос №<?= $id ?> · <?= CM_SUPPLY_STATE[$r['state']] ?></h2><a href="/admin/commerce/requests">Все запросы</a></div>
<div class="cm-row"><div><strong><?= h($r['brand'].' '.$r['sku']) ?></strong><small><?= h($r['title']) ?></small></div>
<div><b><?= $r['qty'] ?> шт. по <?= cm_rub($r['price']) ?></b><small>В запросе от <?= cm_time($r['created']) ?><?= $r['days']===null?'':' · срок '.$r['days'].' дн.' ?></small></div>
<?php if($r['agreed']!==null): ?><div><b>Согласовано по <?= cm_rub($r['agreed']) ?></b><small><?= cm_supply_deadline($r) ?></small></div><?php endif ?>
</div>
<?php if($issue): ?><p class="cm-warning"><?= $issue ?></p><?php endif ?>
<?php if($contact): ?><div class="cm-row"><strong><?= h($contact['name']) ?></strong><span><?= h($contact['email']) ?></span><span><?= h($contact['phone']) ?></span>
<?php if($r['sale']): ?><a href="/admin/commerce/orders?id=<?= $r['sale'] ?>">Заказ №<?= $r['sale'] ?></a><?php endif ?>
</div><?php endif ?>
<?php cm_supply_history($r,true) ?>
</section>
<?php if(!$active)return; ?>
<?php if($owner):
    $p=cm_supply_item($r);
    $o=$r['offer']?cm_supply_source($r):null;
    $price=cm_decimal($r['agreed']??$r['price']);
    $canBuy=cm_supply_available($r,$p);
    $canConfirm=$o&&$o['current']&&$r['qty']>0&&$r['qty']<=99;
    $priceField=cm_field('price','Цена за штуку, ₽',$price,'money',true,'maxlength="16"');
    $noteField=cm_field('message','Сообщение покупателю','','text',false,'maxlength="600"');
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Товар в магазине</h2><a href="/admin/commerce/purchase">Проверить закупки</a></div>
<?php if($p): ?>
<div class="cm-row"><div><a href="/admin/products/<?= $p['id'] ?>"><?= h($p['name']) ?></a><small><?= h($p['brand'].' · '.$p['sku']) ?> · <?= $p['published']?'На витрине':'Скрыт' ?></small></div>
<div><b>Доступно <?= $p['available'] ?> шт. · нужно <?= $r['qty'] ?></b><small>Обычная цена <?= cm_rub($p['usual']?:null) ?></small></div>
<a href="/admin/commerce/stock?sku=<?= rawurlencode($p['sku']) ?>">Остатки</a></div>
<?php if($canBuy): ?>
<details <?= $r['state']!=='ready'||$issue?'open':'' ?>><summary><?= $r['state']==='ready'?'Обновить условия покупки':'Предложить товар со склада' ?></summary>
<?= cm_form('supply_ready',$fields+['product'=>$p['id'],'item'=>$p['stamp']],'cm-stack') ?>
<div class="cm-grid"><?= $priceField.cm_field('hours','Срок для покупки, часов',24,'number',true,'min="1" max="168"') ?></div>
<?= $noteField ?>
<p>Цена действует только для этого запроса. Товар остаётся в продаже до оформления. Любое изменение остатка потребует повторной проверки.</p>
<?= cm_check('confirm','Сверил товар №'.$p['id'].', бренд и наличие '.$r['qty'].' шт. Подтверждаю цену для покупателя.',false,true).cm_end('Открыть оформление') ?>
</details>
<?php else: ?><p>Проверьте публикацию, обычную цену и остаток за вычетом запаса. Оформление доступно для 1–99 шт.</p><?php endif ?>
<?php elseif(cm_supply_has_sku($r)): ?>
<p class="cm-warning">Артикул уже есть в каталоге. Для покупки нужна одна карточка с точным совпадением артикула и бренда.</p>
<a href="/admin/products">Сверить каталог</a>
<?php elseif($o&&$o['current']): ?>
<p>Артикула нет в каталоге. Черновик получит данные поставщика и останется скрытым. Приёмку и цену продажи оформите отдельно.</p>
<?= cm_form('supply_draft',$fields+['source'=>$o['stamp']],'cm-stack').cm_check('confirm','Проверил данные поставщика для карточки',false,true).cm_end('Создать черновик товара',false) ?>
<?php else:cm_empty('Нет точного товара. Обновите прайс перед созданием черновика.');endif ?>
</section>
<?php if($o): ?>
<section class="cm-sheet">
<div class="cm-row"><h2><?= h($o['name']) ?></h2><a href="/admin/commerce/suppliers?<?= h(http_build_query(['supplier'=>$o['supplier'],'sku'=>$r['sku'],'brand'=>$r['brand']])) ?>">Прайс и закупка</a></div>
<div class="cm-row"><div><strong><?= h($o['title']) ?></strong><small><?= h($o['brand'].' · '.$o['sku']) ?> · <?= cm_time($o['updated']) ?></small></div>
<div>Закупка <?= cm_rub($o['cost']) ?><small>С наценкой <?= cm_rub($o['retail']) ?></small></div>
<div>Остаток <?= $o['qty'] ?> шт.<small>С учётом запаса <?= $o['eta'] ?> дн.</small><?php if($o['dispatch']): ?><small><?= h($o['window']) ?></small><?php endif ?></div>
</div>
<?php if($canConfirm): ?>
<details <?= !$canBuy&&$r['state']!=='confirmed'||$issue?'open':'' ?>><summary>Подтвердить будущую поставку</summary>
<?= cm_form('supply_confirm',$fields+['source'=>$o['stamp']],'cm-stack') ?>
<div class="cm-grid"><?= $priceField.cm_field('date','Ожидаем в магазине до',date('Y-m-d',strtotime('+'.$o['eta'].' days')),'date',true,'min="'.date('Y-m-d').'" max="'.date('Y-m-d',strtotime('+730 days')).'"') ?></div>
<?= $noteField ?>
<p>Покупатель увидит цену и дату. После приёмки откройте оформление отдельно. Новые условия заменят предыдущие.</p>
<?= cm_check('confirm','Поставщик подтвердил цену, срок и наличие '.$r['qty'].' шт.',false,true).cm_end('Подтвердить поставку',!$canBuy) ?>
</details>
<?php else: ?><p class="cm-warning">Проверьте видимость, дату прайса и количество товара. Для подтверждения поставки нужны актуальные данные на 1–99 шт.</p><?php endif ?>
</section>
<?php endif;endif ?>
<?php if($owner||$waiting): ?>
<section class="cm-sheet"><h2>Ответ покупателю</h2>
<?php if($waiting): ?>
<details <?= !$owner?'open':'' ?>><summary>Сообщить о проверке</summary>
<?= cm_form('supply_review',$fields,'cm-stack').cm_field('message','Что уточняете и когда ответите','','textarea',true,'maxlength="600"').cm_end('Отправить ответ',!$owner) ?>
</details>
<?php endif ?>
<details><summary>Закрыть запрос без поставки</summary>
<?= cm_form('supply_reject',$fields,'cm-stack').cm_field('message','Причина для покупателя','','textarea',true,'maxlength="600"')
    .cm_check('confirm','Закрыть запрос и отозвать предложение',false,true).cm_end('Закрыть запрос',false) ?>
</details>
</section>
<?php else:cm_empty('Изменить согласованные условия и открыть оформление может владелец.');endif ?>
