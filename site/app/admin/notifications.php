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
  if (is_owner() && isset($_POST['tg_act'])) {
    // значения приходят закодированными (поле_e = base64): так фильтр хостинга не принимает ключ бота за атаку
    $val = fn(string $k): string => trim(post_plain($k));
    $act = (string)$_POST['tg_act'];
    $back = '/admin/notifications#telegram';
    if (!rate_hit('admin-tg:' . $uid, 30, 600)) { flash('Слишком много попыток. Подождите несколько минут.', 'err'); redirect($back); }
    if ($act === 'key') {
      $token = preg_replace('~\s+~', '', $val('bot'));
      if (!preg_match('~^\d{5,15}:[A-Za-z0-9_-]{30,50}$~D', $token)) { flash('Это не похоже на ключ бота. Он выглядит так: 1234567890:AAH… — скопируйте его целиком из сообщения @BotFather.', 'err'); redirect($back); }
      $r = tg_api($token, 'getMe');
      if (empty($r['ok'])) { flash(h(tg_human_error($r)), 'err'); redirect($back); }
      $was = tg_token();
      setting_save('tg_bot', mail_secret_enc($token));
      setting_save('tg_bot_info', ['id' => (int)$r['result']['id'], 'username' => (string)($r['result']['username'] ?? ''), 'name' => (string)($r['result']['first_name'] ?? '')]);
      if ($was !== '' && explode(':', $was)[0] !== explode(':', $token)[0]) { setting_save('tg_chat', ''); setting_save('tg_chat_title', ''); }
      unset($_SESSION['tg_found']);
      flash(h('Бот @' . ($r['result']['username'] ?? '') . ' подключён. Теперь выберите, куда присылать уведомления — шаг 2.'));
      redirect($back);
    }
    $token = tg_token();
    if ($token === '' && $act !== 'off') { flash('Сначала сохраните ключ бота — шаг 1.', 'err'); redirect($back); }
    if ($act === 'find') {
      try {
        $chats = tg_find_chats($token);
        $_SESSION['tg_found'] = $chats;
        flash($chats ? 'Нашли ' . count($chats) . ' ' . plural(count($chats), 'чат', 'чата', 'чатов') . ' — выберите нужный.' : 'Бот пока не получил ни одного сообщения. Откройте бота в Telegram, нажмите «Старт» (или добавьте бота в группу) и нажмите «Найти чат» ещё раз.', $chats ? 'ok' : 'warn');
      } catch (Throwable $e) { flash(h($e->getMessage()), 'err'); }
      redirect($back);
    }
    if ($act === 'pick' || $act === 'manual') {
      $chat = $act === 'pick' ? (string)($_POST['chat_pick'] ?? '') : $val('chat');
      if (!preg_match('~^-?\d{1,20}$~D', $chat)) { flash('Номер чата — число, например 123456789 или -1001234567890.', 'err'); redirect($back); }
      $title = '';
      foreach ($_SESSION['tg_found'] ?? [] as $c) if ($c['id'] === $chat) $title = $c['name'] . ' · ' . tg_chat_kind($c['type']);
      if ($title === '') { $r = tg_api($token, 'getChat', ['chat_id' => $chat]); if (empty($r['ok'])) { flash(h(tg_human_error($r)), 'err'); redirect($back); } $c = $r['result']; $title = ($c['title'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''))) . ' · ' . tg_chat_kind($c['type']); }
      setting_save('tg_chat', $chat); setting_save('tg_chat_title', $title);
      unset($_SESSION['tg_found']);
      $r = tg_send('AVTO-M: уведомления о заявках подключены. Сюда будут приходить номер новой заявки и ссылка на неё в админке.');
      setting_save('tg_last', ['at' => date('Y-m-d H:i:s'), 'ok' => !empty($r['ok']), 'error' => empty($r['ok']) ? tg_human_error($r) : '']);
      flash(empty($r['ok']) ? h('Чат сохранён, но сообщение не дошло: ' . tg_human_error($r)) : 'Готово: в Telegram отправлено проверочное сообщение.', empty($r['ok']) ? 'warn' : 'ok');
      redirect($back);
    }
    if ($act === 'test') {
      $r = tg_send('Проверка AVTO-M: уведомления о заявках работают. ' . date('d.m.Y H:i'));
      setting_save('tg_last', ['at' => date('Y-m-d H:i:s'), 'ok' => !empty($r['ok']), 'error' => empty($r['ok']) ? tg_human_error($r) : '']);
      flash(empty($r['ok']) ? h(tg_human_error($r)) : 'Сообщение отправлено — проверьте Telegram.', empty($r['ok']) ? 'err' : 'ok');
      redirect($back);
    }
    if ($act === 'off') {
      foreach (['tg_bot', 'tg_chat', 'tg_chat_title', 'tg_bot_info', 'tg_last'] as $k) setting_save($k, '');
      q("DELETE FROM outbound_events WHERE kind='tg'");
      unset($_SESSION['tg_found']);
      flash('Telegram отключён.');
      redirect($back);
    }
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
<?php if(is_owner()):
  if (setting_raw('tg_bot') && !setting_raw('tg_bot_info') && tg_token() !== '') { $r = tg_api(tg_token(), 'getMe'); if (!empty($r['ok'])) setting_save('tg_bot_info', ['id' => (int)$r['result']['id'], 'username' => (string)($r['result']['username'] ?? ''), 'name' => (string)($r['result']['first_name'] ?? '')]); }
  $tgBot = setting_raw('tg_bot') ? (setting_raw('tg_bot_info') ?: ['username' => '', 'name' => 'бот сохранён']) : null;
  $tgChat = (string)(setting_raw('tg_chat') ?: ''); $tgTitle = (string)(setting_raw('tg_chat_title') ?: '');
  $tgLast = setting_raw('tg_last') ?: null; $tgFound = $_SESSION['tg_found'] ?? null;
  $tgLink = $tgBot && $tgBot['username'] ? 'https://t.me/' . $tgBot['username'] : '';
  $tgStep = !$tgBot ? 1 : (!$tgChat ? 2 : 3);
?>
<section class="a-card tg" id="telegram">
  <div class="tg-head"><h2>Telegram</h2><?php if ($tgStep === 3): ?><span class="a-pill a-pill-ok">Подключён</span><?php else: ?><span class="a-pill a-pill-gray">Не подключён</span><?php endif; ?></div>
  <p class="a-muted">Бот присылает в Telegram сообщение о каждой новой заявке: её номер и ссылку в админку. Имя, телефон и текст клиента в Telegram не уходят.</p>
  <ol class="tg-steps">
    <li class="<?= $tgBot ? 'is-done' : 'is-now' ?>">
      <h3><span class="tg-n" aria-hidden="true"><?= $tgBot ? a_icon('check') : 1 ?></span>Бот для сайта</h3>
      <?php if ($tgBot): ?>
        <p>Подключён бот <b><?= h($tgBot['name']) ?></b><?php if ($tgLink): ?> · <a href="<?= h($tgLink) ?>" target="_blank" rel="noopener">@<?= h($tgBot['username']) ?></a><?php endif; ?></p>
        <details class="tg-more"><summary>Заменить ключ бота</summary>
      <?php else: ?>
        <ol class="tg-how">
          <li>Откройте в Telegram <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> — это официальный бот Telegram для создания ботов.</li>
          <li>Отправьте ему команду <code>/newbot</code>, затем имя бота (например, «Заявки AVTO-M») и адрес, который заканчивается на <code>bot</code> (например, <code>avtom_leads_bot</code>).</li>
          <li>В ответ придёт ключ вида <code>1234567890:AAH…</code> — скопируйте его целиком и вставьте ниже.</li>
        </ol>
      <?php endif; ?>
      <form method="post" class="tg-form" data-enc-form><?= csrf_field() ?><input type="hidden" name="tg_act" value="key">
        <?= a_field('bot', 'Ключ бота от @BotFather', '', ['type' => 'password', 'placeholder' => '1234567890:AAH…', 'attrs' => ' autocomplete="off" spellcheck="false" required data-enc']) ?>
        <button class="a-btn a-btn-primary" type="submit"><?= $tgBot ? 'Заменить ключ' : 'Проверить и сохранить' ?></button>
      </form>
      <?php if ($tgBot): ?></details><?php endif; ?>
    </li>
    <li class="<?= $tgStep === 2 ? 'is-now' : ($tgStep === 3 ? 'is-done' : 'is-wait') ?>">
      <h3><span class="tg-n" aria-hidden="true"><?= $tgChat ? a_icon('check') : 2 ?></span>Куда присылать</h3>
      <?php if ($tgChat): ?><p>Уведомления приходят в <b><?= h($tgTitle ?: 'чат ' . $tgChat) ?></b></p><?php endif; ?>
      <?php if ($tgBot): ?>
        <?php if (!$tgChat): ?>
        <ul class="tg-how">
          <li><b>Себе в Telegram:</b> откройте бота<?php if ($tgLink): ?> <a class="a-btn a-btn-soft a-btn-sm" href="<?= h($tgLink) ?>" target="_blank" rel="noopener">@<?= h($tgBot['username']) ?></a><?php endif; ?> и нажмите «Старт».</li>
          <li><b>В рабочую группу:</b> добавьте бота в группу как участника и напишите в группе любое сообщение.</li>
          <li>Затем нажмите «Найти чат» и выберите его из списка.</li>
        </ul>
        <?php endif; ?>
        <?php if ($tgFound): ?>
          <form method="post" class="tg-pick"><?= csrf_field() ?><input type="hidden" name="tg_act" value="pick">
            <fieldset><legend class="a-lbl">Выберите чат</legend>
              <?php foreach ($tgFound as $i => $c): ?><label class="tg-chat"><input type="radio" name="chat_pick" value="<?= h($c['id']) ?>"<?= $i === 0 ? ' checked' : '' ?>><span><b><?= h($c['name']) ?></b><small><?= h(tg_chat_kind($c['type'])) ?></small></span></label><?php endforeach; ?>
            </fieldset>
            <button class="a-btn a-btn-primary" type="submit">Присылать сюда</button>
          </form>
        <?php endif; ?>
        <div class="a-btns">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="tg_act" value="find"><button class="a-btn <?= $tgChat || $tgFound ? 'a-btn-soft' : 'a-btn-primary' ?>" type="submit"><?= a_icon('search') ?><span><?= $tgChat ? 'Выбрать другой чат' : 'Найти чат' ?></span></button></form>
        </div>
        <details class="tg-more"><summary>Ввести номер чата вручную</summary>
          <form method="post" class="tg-form" data-enc-form><?= csrf_field() ?><input type="hidden" name="tg_act" value="manual">
            <?= a_field('chat', 'Номер чата', '', ['placeholder' => 'Например, 123456789 или -1001234567890', 'hint' => 'Для группы номер начинается с минуса. Узнать его можно у бота @getmyid_bot.', 'attrs' => ' inputmode="numeric" autocomplete="off" required data-enc']) ?>
            <button class="a-btn a-btn-soft" type="submit">Сохранить номер</button>
          </form>
        </details>
      <?php else: ?><p class="a-muted">Станет доступно после шага 1.</p><?php endif; ?>
    </li>
    <li class="<?= $tgStep === 3 ? 'is-now' : 'is-wait' ?>">
      <h3><span class="tg-n" aria-hidden="true">3</span>Проверка</h3>
      <?php if ($tgStep === 3): ?>
        <?php if ($tgLast): ?><p class="<?= $tgLast['ok'] ? 'tg-ok' : 'a-err' ?>"><?= $tgLast['ok'] ? 'Последнее сообщение доставлено' : 'Последнее сообщение не доставлено' ?> · <?= h(ru_date($tgLast['at'])) ?><?= $tgLast['ok'] ? '' : '. ' . h($tgLast['error']) ?></p><?php endif; ?>
        <div class="a-btns">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="tg_act" value="test"><button class="a-btn a-btn-tone a-tone-mint" type="submit">Отправить проверочное сообщение</button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="tg_act" value="off"><button class="a-btn a-btn-ghost" type="submit" data-confirm="Отключить уведомления в Telegram? Ключ бота и чат будут удалены из настроек.">Отключить Telegram</button></form>
        </div>
      <?php else: ?><p class="a-muted">После выбора чата бот пришлёт проверочное сообщение.</p><?php endif; ?>
    </li>
  </ol>
</section>
<?php endif; a_foot(); ?>
