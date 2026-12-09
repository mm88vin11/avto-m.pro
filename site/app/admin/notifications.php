<?php
if (!defined('AVTOM')) exit;
$uid=(int)admin_user()['id'];
if(a_require_post()){
  if (isset($_POST['mail_seen'])) {
    $lastId=(int)q_val('SELECT MAX(id) FROM lead_mail_alerts');
    $through=min($lastId,(int)$_POST['mail_seen']);
    if ($through>admin_mail_seen($uid)) setting_save('mail_alert_seen.'.$uid,$through);
    redirect('/admin/notifications#mail-alerts');
  }
  if (isset($_POST['test_endpoint'])) {
    $sub = q_one('SELECT * FROM admin_push WHERE user_id=? AND endpoint=?', [$uid, (string)$_POST['test_endpoint']]);
    if (!$sub || !push_ready()) json_out(['ok'=>false,'message'=>'Сначала подключите уведомления на этом устройстве.'],422);
    if (!rate_hit('admin-push-test:'.$uid, 4, 600)) json_out(['ok'=>false,'message'=>'Слишком много проверок. Повторите через несколько минут.'],429);
    $code = push_send_sub($sub,['title'=>'Проверка звука · AVTO-M','url'=>site_url('/admin/notifications'),'tag'=>'avtom-test-'.bin2hex(random_bytes(8))]);
    $ok=$code>=200 && $code<300;
    $expired=in_array($code,[404,410],true);
    json_out(['ok'=>$ok,'reconnect'=>$expired,'message'=>$ok
      ? 'Тест принят. Проверьте звук и баннер на этом устройстве.'
      : ($expired ? 'Подписка истекла. Нажмите «Подключить это устройство» ещё раз.' : 'Тест не принят службой уведомлений'.($code ? ' (код '.$code.').' : '. Проверьте соединение.'))]);
  }
  if (isset($_POST['device_off'])) {
    $endpoint=(string)$_POST['device_off'];
    q('DELETE FROM admin_push WHERE user_id=? AND endpoint=?',[$uid,$endpoint]);
    if (($_SESSION['push_endpoint'] ?? '')===$endpoint) unset($_SESSION['push_endpoint']);
    json_out(['ok'=>true]);
  }
  if (isset($_POST['subscription'])) {
    $sub=json_decode((string)$_POST['subscription'],true);
    $endpoint=$sub['endpoint'] ?? '';
    $key=$sub['keys']['p256dh'] ?? ''; $auth=$sub['keys']['auth'] ?? '';
    if (!push_ready() || !is_string($endpoint) || !push_endpoint_host($endpoint) || !is_string($key) || !is_string($auth)
        || strlen(b64u_dec($key))!==65 || b64u_dec($key)[0]!=="\x04" || strlen(b64u_dec($auth))!==16) {
      json_out(['ok'=>false,'message'=>'Браузер передал некорректную подписку. Подключите устройство повторно.'],422);
    }
    q('INSERT INTO admin_push(user_id,endpoint,p256dh,auth) VALUES(?,?,?,?) ON CONFLICT(endpoint) DO UPDATE SET user_id=excluded.user_id,p256dh=excluded.p256dh,auth=excluded.auth',[$uid,$endpoint,$key,$auth]);
    $_SESSION['push_endpoint']=$endpoint;
    $device=q_one('SELECT last_attempt,last_code,last_ok FROM admin_push WHERE user_id=? AND endpoint=?',[$uid,$endpoint]);
    json_out(['ok'=>true,'last_ok'=>$device['last_ok'] ? date('d.m H:i',$device['last_ok']) : null,
      'last_failed'=>$device['last_attempt'] && !($device['last_code']>=200 && $device['last_code']<300)]);
  }
  if(is_owner()){
    $token=trim($_POST['bot']??'');$chat=trim($_POST['chat']??'');
    if (($token && !preg_match('~^\d+:[A-Za-z0-9_-]{20,}$~D',$token)) || ($chat && !preg_match('~^-?\d{1,20}$~D',$chat))) flash('Проверьте токен и числовой ID чата.','err');
    else { if($token)setting_save('tg_bot',mail_secret_enc($token));setting_save('tg_chat',$chat);flash('Настройки сохранены.'); }
  }
  redirect('/admin/notifications');
}
$seen=admin_mail_seen($uid);
$mailAlerts=q_all('SELECT n.id,e.lead_id,e.at,e.text FROM lead_mail_alerts n JOIN lead_events e ON e.id=n.event_id ORDER BY n.id DESC LIMIT 50');
a_head('Уведомления','/notifications'); ?>
<h1>Уведомления</h1>
<section class="a-card" id="mail-alerts">
  <h2>Почта по заявкам</h2>
  <?php if (!$mailAlerts): ?><p class="a-muted">Ошибок отправки нет.</p><?php else: ?>
    <?php if ((int)$mailAlerts[0]['id']>$seen): ?>
      <form method="post"><?= csrf_field() ?><button type="submit" class="a-btn a-btn-soft" name="mail_seen" value="<?= (int)$mailAlerts[0]['id'] ?>">Отметить прочитанными</button></form>
    <?php endif; ?>
    <ul class="a-timeline"><?php foreach ($mailAlerts as $alert): $unread=(int)$alert['id']>$seen; ?>
      <li><div><a href="/admin/leads/<?= (int)$alert['lead_id'] ?>"><b>Письмо не доставлено · заявка №<?= h(lead_number($alert['lead_id'])) ?></b></a>
        <?php if ($unread): ?> <strong class="a-mail-badge">Новое</strong><?php endif; ?>
        <small><?= h(ru_date($alert['at'])) ?></small>
        <?php if (str_contains($alert['text'],PHP_EOL)): ?><small><?= nl2br(h(explode(PHP_EOL,$alert['text'],2)[1])) ?></small><?php endif; ?>
      </div></li>
    <?php endforeach; ?></ul>
  <?php endif; ?>
</section>
<?php if ($err=setting_raw('inbox_status')): ?><p class="a-card">Входящая почта · <?= h($err) ?></p><?php endif; ?><section class="a-card"><h2>Уведомления на этом устройстве</h2>
<p>Новые заявки, ответы клиентов и ошибки доставки. На iPhone откройте админку с экрана «Домой». Для звука включите его в системных настройках уведомлений и проверьте режим «Фокус».</p>
<?php if(push_ready()): ?><div class="a-btns" data-push-device>
<button type="button" class="a-btn a-btn-primary" data-enable-push="<?= h(push_vapid()['pub']) ?>">Подключить это устройство</button>
<button type="button" class="a-btn a-btn-tone a-tone-mint" data-test-push disabled>Проверить звук</button>
<button type="button" class="a-btn a-btn-soft" data-disable-push hidden>Отключить</button>
</div><p class="a-muted" data-push-status role="status">Проверяем подключение…</p><?php else: ?><p>Уведомления браузера недоступны на хостинге.</p><?php endif; ?></section>
<?php if(is_owner()): ?><form class="a-card" method="post"><?= csrf_field() ?><details><summary>Telegram · дополнительный канал</summary><p>Скопируйте ключ у @BotFather, добавьте бота в нужный чат и укажите номер этого чата. Для уведомлений браузера эти поля не нужны.</p>
<?= a_field('bot','Ключ от @BotFather','',['type'=>'password','placeholder'=>setting_raw('tg_bot')?'Токен сохранён':'Токен от BotFather']) ?>
<?= a_field('chat','Номер чата Telegram',setting_raw('tg_chat') ?: '') ?><button class="a-btn a-btn-soft">Сохранить Telegram</button></details></form><?php endif; a_foot(); ?>
