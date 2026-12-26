<?php
$c = content('contacts');
$s = site();
meta('title', $c['seo_title']); meta('desc', $c['seo_desc']); meta('canonical', '/contacts');
$point=contact_map_coordinates($s);
$mapQ=rawurlencode($s['map_query'] ?: $s['address']);
$pin=$point ? $point[1].','.$point[0] : '';
$widget=$pin ? 'https://yandex.ru/map-widget/v1/?'.http_build_query(['ll'=>$pin,'pt'=>$pin.',pm2blm','z'=>18,'l'=>'map']) : '';
$routeUrl='https://yandex.ru/maps/?mode=routes&rtext=~'.($point ? rawurlencode($point[0].','.$point[1]) : $mapQ);
$mapUrl=$pin ? 'https://yandex.ru/maps/?'.http_build_query(['ll'=>$pin,'pt'=>$pin.',pm2blm','z'=>18,'l'=>'map']) : 'https://yandex.ru/maps/?text='.$mapQ;
?>
<div class="wrap">
  <?= breadcrumbs([['Контакты', null]]) ?>
  <div class="page-head"><h1><?= h($c['title']) ?></h1><p class="lead"><?= h($c['lead']) ?></p></div>
  <div class="contacts">
    <div class="contact-cards">
      <a class="ccard panel" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click" data-reveal><span class="ccard-ic"><?= icon('phone') ?></span><small>Телефон</small><b><?= h($s['phone']) ?></b><span class="ccard-go">Позвонить<?= icon('arrow') ?></span></a>
      <a class="ccard panel" href="mailto:<?= h($s['email']) ?>" data-reveal><span class="ccard-ic"><?= icon('mail') ?></span><small>Почта</small><b><?= h($s['email']) ?></b><span class="ccard-go">Написать<?= icon('arrow') ?></span></a>
      <a class="ccard panel" href="<?= h($routeUrl) ?>" target="_blank" rel="noopener" data-goal="route_click" data-reveal><span class="ccard-ic"><?= icon('pin') ?></span><small>Адрес</small><b><?= h($s['address']) ?></b><span class="ccard-go">Маршрут в Яндекс Картах<?= icon('external') ?></span></a>
      <div class="ccard panel" data-reveal><span class="ccard-ic"><?= icon('clock') ?></span><small>Часы работы</small><b><?= h($s['hours']) ?></b><span class="ccard-note"><?= h($c['note']) ?></span></div>
    </div>
    <div class="map panel">
      <?php if ($point): ?><iframe src="<?= h($s['map_api_key'] ? '/contact-map' : $widget) ?>" title="Яндекс Карта · <?= h($s['address']) ?>" loading="lazy"></iframe><?php else: ?><div class="map-address"><?= icon('pin') ?><strong><?= h($s['address']) ?></strong></div><?php endif; ?>
      <a class="map-open" href="<?= h($mapUrl) ?>" target="_blank" rel="noopener"><?= icon('external') ?>Открыть в Яндекс Картах</a>
    </div>
    <section class="panel contact-form" aria-labelledby="cf-title">
      <h2 id="cf-title">Напишите нам</h2>
      <p class="muted">Ответим в рабочее время.</p>
      <?php partial('lead_form', ['kind' => 'question', 'id' => 'ctf', 'withCar' => true, 'btn' => 'Отправить', 'commentLabel' => 'Вопрос']); ?>
    </section>
    <section class="panel requisites" aria-labelledby="rq-title">
      <h2 id="rq-title">Реквизиты</h2>
      <dl class="specs">
        <div><dt>Продавец</dt><dd><?= h($s['org_name']) ?></dd></div>
        <div><dt>ИНН</dt><dd><?= h($s['inn']) ?></dd></div>
        <div><dt>ОГРНИП</dt><dd><?= h($s['ogrnip']) ?></dd></div>
      </dl>
    </section>
  </div>
</div>
