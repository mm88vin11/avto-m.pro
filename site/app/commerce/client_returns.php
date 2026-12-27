<?php
if(!defined('AVTOM'))exit;
try{
    $sale=cm_int($_GET['sale']??0,0,2147483647);
    $page=cm_int($_GET['page']??1,1,100000);
    if($sale)cm_order($sale,$cid);
}catch(DomainException){
    cm_empty('Заказ или страница не найдены. Проверьте номер и свой аккаунт.');
    echo '<a href="/account/returns">Все возвраты</a>';
    return;
}
$filter=$sale?' AND o.id=?':'';
$params=$sale?[$cid,$sale]:[$cid];
$returns=q_all("SELECT r.id AS id,r.sale,r.qty,r.state,r.created AS created,r.reason,r.amount,r.bonus,l.title,l.sku,
        o.method,f.ref,f.created payout,0 cancelled
    FROM cm_return r JOIN cm_order o ON r.sale=o.id JOIN cm_line l ON r.line=l.id AND l.sale=o.id
    LEFT JOIN cm_refund f ON f.claim=r.id AND f.sale=r.sale WHERE o.customer=? $filter
    UNION ALL
    SELECT o.id,o.id,0,o.payment,o.updated,'',o.total,o.bonus,'','',o.method,f.ref,f.created,1
    FROM cm_order o LEFT JOIN cm_refund f ON f.sale=o.id AND f.claim IS NULL
    WHERE o.customer=? $filter AND o.market='site' AND o.state='cancelled' AND o.payment IN ('refund_due','refunded')
    ORDER BY created DESC,id DESC,cancelled LIMIT 21 OFFSET ".(($page-1)*20),array_merge($params,$params));
$link=static fn($p)=>h('/account/returns?'.http_build_query(['page'=>$p]+($sale?['sale'=>$sale]:[])));
?>
<div class="cm-actions">
    <a href="/account/orders<?= $sale?'?id='.$sale:'' ?>"><?= $sale?'← К заказу №'.$sale:'← К заказам' ?></a>
    <?php if($sale): ?><a href="/account/returns">Все возвраты</a><?php endif ?>
</div>
<?php if(!$returns): ?>
<section class="cm-sheet">
    <?php if($page>1): ?><p>На этой странице нет возвратов.</p>
    <?php else: ?><p>Заявок пока нет. Откройте полученный заказ и нажмите «Оформить возврат» рядом с товаром.</p><?php endif ?>
</section>
<?php endif;
foreach(array_slice($returns,0,20) as $r):
    $cancel=(bool)$r['cancelled'];
    $claim=$cancel?null:$r['id'];
    $busy=cm_payback_busy($r['sale']);
    $checking=$busy&&$busy['claim']===$claim;
    $document=$r['ref']!==null;
    $settled=$document&&$r['amount']>0;
    $status=match(true){
        $settled=>'Выплата зарегистрирована',
        $document=>'Оформлено без выплаты',
        $checking=>'Проверяем возврат денег',
        $r['amount']>0=>'Ожидает выплаты',
        $r['amount']===0=>'Денежная выплата не требуется',
        $r['state']==='received'=>'Товар на проверке',
        default=>CM_RET[$r['state']]??'Уточните в магазине'
    };
    $next=match(true){
        $settled&&$r['method']!=='offline'=>'Срок зачисления зависит от банка.',
        $document=>'',
        $checking=>'Магазин проверяет ответ платёжного сервиса. Повторная заявка не нужна.',
        $r['amount']!==null=>'',
        $r['state']==='new'=>'Дождитесь решения магазина.',
        $r['state']==='approved'=>'Согласуйте с магазином, где и как передать товар.',
        $r['state']==='received'=>'После осмотра здесь появится расчёт.',
        $r['state']==='rejected'=>'Причину решения можно уточнить в магазине.',
        default=>'Для этой заявки уточните сведения о выплате в магазине.'
    };
?>
<article class="cm-sheet" id="<?= $cancel?'cancel-':'claim-' ?><?= $r['id'] ?>">
    <div class="cm-row"><h2><?= $cancel?'Отмена заказа':'Заявка №'.$claim ?></h2>
        <a href="/account/orders?id=<?= $r['sale'] ?>">Заказ №<?= $r['sale'] ?></a></div>
    <div class="cm-row"><strong><?= h($status) ?></strong>
        <?php if($r['amount']>0): ?><b><?= cm_rub($r['amount']) ?></b><?php endif ?>
    </div>
    <?php if($r['bonus']>0): ?><div class="cm-row"><span>Восстановлено бонусов</span><b><?= cm_rub($r['bonus']) ?></b></div><?php endif ?>
    <?php if($document): ?><small>Документ <?= h($r['ref']) ?> · <?= cm_time($r['payout']) ?></small><?php endif ?>
    <?php if($next!=='')cm_empty($next); ?>
    <?php if(!$cancel): ?>
        <p><?= h($r['title']) ?></p>
        <small>Артикул <?= h($r['sku']) ?> · <?= $r['qty'] ?> шт. · <?= cm_time($r['created']) ?></small>
        <details><summary>Причина возврата</summary><p><?= nl2br(h($r['reason'])) ?></p></details>
    <?php endif ?>
    <div class="cm-actions">
        <?php if($r['amount']!==null): ?><a href="/account/balance?sale=<?= $r['sale'] ?>">Платежи и бонусы</a><?php endif ?>
        <a href="/contacts">Связаться с магазином</a>
    </div>
</article>
<?php endforeach;
if($page>1||count($returns)>20): ?>
<nav class="cm-row" aria-label="Страницы возвратов">
    <?php if($page>1): ?><a href="<?= $link($page-1) ?>">← Назад</a><?php endif ?>
    <span>Страница <?= $page ?></span>
    <?php if(count($returns)>20): ?><a href="<?= $link($page+1) ?>">Дальше →</a><?php endif ?>
</nav>
<?php endif ?>
