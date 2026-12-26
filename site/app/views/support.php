<?php
meta('title', 'Обратиться в поддержку | AVTO-M');
meta('desc', 'Напишите в поддержку AVTO-M: вопрос по заказу, возврату, качеству или совместимости детали. Ответим в рабочее время.');
meta('canonical', '/podderzhka');
$s = site();
?>
<div class="wrap">
  <?= breadcrumbs([['Обратиться в поддержку', null]]) ?>
  <div class="page-head"><h1>Обратиться в поддержку</h1><p class="lead">Вопрос по заказу, возврату, качеству или совместимости детали — напишите, ответим в рабочее время.</p></div>
  <div class="support-grid">
    <section class="panel support-form" aria-label="Форма обращения">
      <?php partial('lead_form', ['kind' => 'support', 'id' => 'sp', 'btn' => 'Отправить обращение', 'commentLabel' => 'Опишите ситуацию', 'commentRequired' => true]); ?>
    </section>
    <aside class="panel support-side">
      <h2>Быстрее по телефону</h2>
      <a class="sb-help-phone" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click"><?= h($s['phone']) ?></a>
      <p class="muted"><?= h($s['hours']) ?></p>
      <ul class="support-tips">
        <li><?= icon('hash') ?><span>Купили на маркетплейсе — укажите номер заказа: возврат и гарантия оформляются по правилам площадки, мы поможем.</span></li>
        <li><?= icon('car') ?><span>Сомневаетесь в совместимости — пришлите VIN-номер или номер кузова.</span></li>
        <li><?= icon('photo') ?><span>Брак или повреждение — опишите, что случилось; фото можно прислать на <a href="mailto:<?= h($s['email']) ?>"><?= h($s['email']) ?></a>.</span></li>
      </ul>
    </aside>
  </div>
</div>
