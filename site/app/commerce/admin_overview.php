<?php
if(!defined('AVTOM'))exit;

$data=cm_workday(is_owner());
$days=$data['days'];
$peak=max(array_column($days,'orders'));
$work=array_sum(array_diff_key($data['states'],['shipped'=>1]));
$channels=cm_channels_list();
$today=end($days);
$labels=['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
$network=cm_cfg('network')===true&&!cm_cfg('network_lock');
?>
<div class="cm-row op-intro">
    <p><?= h(date('d.m.Y').' · '.date('H:i').' мск') ?> · Собственный склад</p>
    <?php if(is_owner()): ?><a href="<?= cm_page('orders') ?>?unified=1">Все заказы и склады</a><?php endif ?>
    <a href="<?= cm_page('fbo') ?>">Заказы со складов площадок</a>
</div>
<section class="cm-sheet op-volume">
  <div class="cm-row"><h2>Заказы за 7 дней</h2><a href="<?= cm_page('orders') ?>">Все заказы</a></div>
  <div class="op-week">
    <div class="op-stats">
      <div><small>Сегодня</small><strong><?= $today['orders'] ?></strong><small><?= cm_rub($today['value']) ?></small></div>
      <div><small>За 7 дней</small><strong><?= array_sum(array_column($days,'orders')) ?></strong><small><?= cm_rub(array_sum(array_column($days,'value'))) ?></small></div>
      <div><small>Отменено за 7 дней</small><strong><?= array_sum(array_column($days,'cancelled')) ?></strong><small>Исключены из сумм</small></div>
    </div>
    <div class="op-days" role="group" aria-label="Открыть заказы за день, без отменённых">
    <?php foreach($days as $key=>$d): $t=strtotime($key);$height=$d['orders']?max(4,round(58*$d['orders']/$peak)):0; ?>
      <a href="<?= cm_page('orders').'?state=live&amp;day='.$key ?>" aria-label="<?= date('d.m.Y',$t).' · Заказов без отмен — '.$d['orders'].' · '.cm_rub($d['value']) ?>" <?= $key===array_key_last($days)?'aria-current="date"':'' ?> title="<?= date('d.m.Y',$t).' · '.cm_rub($d['value']) ?>">
      <b><?= $d['orders'] ?></b>
      <svg viewBox="0 0 36 60" width="36" height="60" aria-hidden="true"><rect x="0" y="<?= 60-$height ?>" width="36" height="<?= $height ?>" rx="3"/></svg>
      <span><?= $labels[(int)date('N',$t)-1] ?> <time datetime="<?= $key ?>"><?= date('d',$t) ?></time></span>
      </a>
    <?php endforeach ?>
    </div>
  </div>
  <small>Суммы включают доставку и неоплаченные заказы. Нажмите на день, чтобы посмотреть заказы. <?php if(is_owner()): ?><a href="<?= cm_page('finance') ?>">Выручка и прибыль</a><?php endif ?></small>
</section>
<div class="op-grid">
  <section class="cm-sheet op-queue"><h2>Что требует внимания</h2>
  <?php if(!$data['queue']): ?>
    <p>По данным магазина срочных задач нет.</p>
  <?php endif ?>
  <?php foreach($data['queue'] as $item): ?>
    <a class="op-task" href="<?= h($item['href']) ?>"><span><?= h($item['label']) ?><small><?= h($item['hint']) ?></small></span>
      <strong><?= $item['qty'] ?></strong></a>
  <?php endforeach ?>
  <?php if(is_owner()): ?>
    <div class="op-sync">
    <h3>Синхронизация</h3>
    <?php if(!$network): ?>
      <p>Обмен выключен. Новые заказы и статусы с площадок пока не поступают.</p>
    <?php else: ?>
      <?php $sync=q_one('SELECT MAX(updated) recent, SUM(error<>"") problems FROM cm_sync'); ?>
      <p><?= empty($sync['recent'])?'Статусов обмена пока нет.':'Последняя проверка '.cm_time((int)$sync['recent']).'.' ?>
      <?= !empty($sync['problems'])?'Есть ошибки у подключённых магазинов.':'' ?></p>
    <?php endif ?>
    <div class="cm-actions"><a href="<?= cm_page('connections').'?section=check' ?>">Проверить настройки</a><a href="<?= cm_page('jobs') ?>">Очередь</a></div>
    </div>
  <?php endif ?>
  </section>
  <section class="cm-sheet op-focus"><h2>К сборке и выдаче · <?= $work ?></h2>
    <?php if(!$data['focus']): ?>
      <p>Все текущие заказы обработаны. Новые появятся здесь в порядке поступления.</p>
    <?php else: ?>
    <?php foreach($data['focus'] as $order): ?>
      <a class="op-task" href="<?= cm_page('orders').'?id='.$order['id'] ?>">
        <span>№<?= $order['id'] ?> · <?= h($channels[$order['market'].'.'.$order['shop']]??CM_MARKETS[$order['market']]??'Магазин') ?>
         <small><?= cm_time($order['created']).' · '.CM_PAY[$order['payment']] ?></small></span>
        <span><?= cm_rub($order['total']) ?><small><?= CM_STATE[$order['state']] ?></small></span>
      </a>
    <?php endforeach ?>
    <?php endif ?>
    <div class="cm-actions"><a href="<?= cm_page('orders').'?state=shipped' ?>">В доставке · <?= (int)($data['states']['shipped']??0) ?></a>
      <a href="<?= cm_page('stock') ?>">Проверить склад</a></div>
  </section>
</div>
<?php if(is_owner()): ?>
<section class="cm-sheet op-start">
<h2>Быстрый переход</h2>
<div class="cm-actions">
<a href="<?= cm_page('suppliers') ?>">Найти у поставщика</a>
<a href="<?= cm_page('cards') ?>">Подготовить карточку</a>
<a href="<?= cm_page('cost') ?>">Проверить маржу</a>
<a href="<?= cm_page('inventory') ?>">Сверить остатки</a>
<a href="<?= cm_page('crm').'?marketing=compose' ?>">Создать рассылку</a>
</div></section>
<?php endif ?>
