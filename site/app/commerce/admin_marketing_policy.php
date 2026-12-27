<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Настройки доступны владельцу.');
$queued=(int)q_val("SELECT COUNT(*) FROM cm_mkt_member WHERE state='queued'");
$transport=cm_marketing_ready()&&cm_notice_ready();
?>
<section class="cm-sheet">
<div class="cm-top"><h2>Настройки рассылок</h2><strong><?= $policy['active']?'Реклама разрешена':'Реклама отключена' ?></strong></div>
<p>Здесь регулируются только письма с предложениями магазина. Подтверждение почты, вход по коду и сообщения о заказах работают по своим правилам.</p>
<div class="biz-report">
<div>Согласие и почта подтверждены<strong><?= (int)q_val('SELECT COUNT(*) FROM cm_customer WHERE verified=1 AND consent=1') ?></strong></div>
<div>Ожидают отправки<strong><?= $queued ?></strong></div>
<div>Обмен и почта<strong><?= $transport?'Настроены':'Проверить' ?></strong></div>
</div>
<?php if(!$transport): ?>
<p class="cm-notice">Для запуска проверьте отправителя, SMTP, адрес магазина с HTTPS и <a href="/admin/commerce/connections">разрешения на обмен и почту</a>. Готовить и проверять рассылки можно сейчас.</p>
<?php endif ?>
<?php if($queued): ?>
<p class="cm-warning"><a href="?marketing=history">Проверьте ожидающие письма</a>. При отключении отменятся все ещё не начатые отправки. Ужесточение условий может исключить получателей из очереди. Отправленные письма и начисленные бонусы сохранятся.</p>
<?php endif ?>
<?= cm_form('mkt_policy',['version'=>$policy['version'],'queued'=>$queued],'cm-stack') ?>
<div class="cm-grid">
<?= cm_field('audience','Получателей на рассылку',$policy['audience'],'number',true,'min="0" max="1000000"')
    .cm_field('budget','Бюджет бонусов на рассылку, ₽',cm_decimal($policy['budget']),'money')
    .cm_field('gap','Минимальный перерыв, дней',$policy['gap'],'number',true,'min="0" max="365"') ?>
</div>
<small>Для включения укажите предел получателей от одного. Нулевой бюджет допускает письма без бонусов. Перерыв от 0 до 365 дней действует для одного покупателя по всем акциям. При нуле совпадающие тема и текст всё равно проверяются в пределах суток.</small>
<?= cm_check('active','Разрешить рекламные письма после отдельного подтверждения каждой рассылки',(bool)$policy['active']) ?>
<?php if($queued): ?><small>Чтобы сохранить настройки с выключенной рекламой, подтвердите остановку очереди.</small>
<?= cm_check('stop_all','При отключении отменить все оставшиеся письма · '.$queued) ?>
<?php endif ?>
<?= cm_check('confirm','Проверил разрешение, лимиты и влияние на очередь',false,true)
    .cm_end('Сохранить настройки рассылок',true,'data-confirm="Применить настройки рекламных писем?"') ?>
<?php if($policy['updated']): ?><small>Сохранил <?= h($policy['actor']) ?> · <?= cm_time($policy['updated']) ?></small><?php endif ?>
</section>
