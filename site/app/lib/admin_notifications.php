<?php
if (!defined('AVTOM')) exit;
function push_ready() { return function_exists('openssl_pkey_derive') && function_exists('curl_init') && in_array('aes-128-gcm', openssl_get_cipher_methods(), true); }
function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec($s) { $s = strtr((string)$s, '-_', '+/'); return (string)base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function push_pad32($s) { return str_pad((string)$s, 32, "\0", STR_PAD_LEFT); }
/** Открытый ключ P-256 (65 байт, 0x04||X||Y) → PEM для openssl. */
function push_pub_pem($raw) { return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n"; }
function push_new_key() { return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); }
function push_raw_pub($key) { $d = openssl_pkey_get_details($key); return "\x04" . push_pad32($d['ec']['x']) . push_pad32($d['ec']['y']); }

/** Ключи VAPID: ['pem' => закрытый, 'pub' => открытый base64url]. */
function push_vapid() {
  $j = setting_raw('push.vapid');
  if (!is_array($j) || empty($j['pem'])) {
    $k = push_new_key(); openssl_pkey_export($k, $pem);
    $j = ['pem' => $pem, 'pub' => b64u(push_raw_pub($k))];
    q('INSERT OR IGNORE INTO settings(key,value,updated_at) VALUES(?,?,?)',['push.vapid',json_encode($j),now()]);
    $j=json_decode(q_val('SELECT value FROM settings WHERE key=?',['push.vapid']),true);
  }
  return $j;
}
/** Подпись ES256 из DER в «сырой» вид r||s (64 байта), как требует JWT. */
function push_der2raw($der) {
  $rl = ord($der[3]); $r = substr($der, 4, $rl); $sl = ord($der[5 + $rl]); $s = substr($der, 6 + $rl, $sl);
  return push_pad32(ltrim($r, "\0")) . push_pad32(ltrim($s, "\0"));
}
function push_jwt($aud, array $v) {
  $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
  $p = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:' . (site('email') ?: 'info@avto-m.pro')]));
  openssl_sign($h . '.' . $p, $der, openssl_pkey_get_private($v['pem']), OPENSSL_ALGO_SHA256);
  return $h . '.' . $p . '.' . b64u(push_der2raw($der));
}
/** Шифрование тела по RFC 8291 (aes128gcm, одна запись). */
function push_encrypt($payload, $p256dh, $auth, $salt = null, $asKey = null) {
  $ua = b64u_dec($p256dh); $authS = b64u_dec($auth);
  if (strlen($ua) !== 65 || strlen($authS) < 16) return null;
  $as = $asKey ?: push_new_key(); $asPub = push_raw_pub($as);
  $shared = openssl_pkey_derive(openssl_pkey_get_public(push_pub_pem($ua)), $as, 32);
  if ($shared === false) return null;
  $prkKey = hash_hmac('sha256', $shared, $authS, true);
  $ikm = hash_hmac('sha256', "WebPush: info\0" . $ua . $asPub . "\x01", $prkKey, true);
  $salt = $salt ?: random_bytes(16);
  $prk = hash_hmac('sha256', $ikm, $salt, true);
  $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
  $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
/** Отправить одну подписку. @return int HTTP-код (0 — сеть) */
function push_send_sub(array $s, array $msg) {
  $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE), $s['p256dh'], $s['auth']);
  if ($body === null) return 400;
  $u = parse_url($s['endpoint']); $aud = $u['scheme'] . '://' . $u['host'];
  $ip = push_public_ip($s['endpoint']);
  if ($ip === '') { push_record_attempt((int)$s['id'],0); return 0; }
  $v = push_vapid();
  $ch = curl_init($s['endpoint']);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RESOLVE => [$u['host'] . ':443:' . $ip],
    CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: high', 'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'Authorization: vapid t=' . push_jwt($aud, $v) . ', k=' . $v['pub']]]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  push_record_attempt((int)$s['id'],$code);
  return $code;
}
function push_record_attempt(int $id,int $code): void {
  if (in_array($code,[404,410],true)) q('DELETE FROM admin_push WHERE id=?',[$id]);
  else q('UPDATE admin_push SET last_attempt=?,last_code=?,last_ok=CASE WHEN ? BETWEEN 200 AND 299 THEN ? ELSE last_ok END WHERE id=?',
    [time(),$code,$code,time(),$id]);
}
function push_endpoint_host(string $endpoint): string {
  if (strlen($endpoint)>2048) return '';
  $u=parse_url($endpoint);
  $host=strtolower($u['host'] ?? '');
  if (($u['scheme']??'')!=='https' || isset($u['user']) || isset($u['pass']) || isset($u['fragment']) || ($u['port']??443)!==443 ||
      !preg_match('~^(?:fcm\.googleapis\.com|(?:[a-z0-9-]+\.)*push\.apple\.com|(?:[a-z0-9-]+\.)*push\.services\.mozilla\.com|(?:[a-z0-9-]+\.)*notify\.windows\.com)$~D',$host)) return '';
  return $host;
}
function push_public_ip(string $endpoint): string {
  $host=push_endpoint_host($endpoint);
  if ($host==='') return '';
  $ip=gethostbyname($host);
  return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE) ? $ip : '';
}
function admin_mail_seen(int $userId): int {
  return (int)setting_raw('mail_alert_seen.'.$userId);
}
function admin_mail_unread(int $userId): int {
  return (int)q_val('SELECT COUNT(*) FROM lead_mail_alerts WHERE id>?',[admin_mail_seen($userId)]);
}
// Уведомление может ждать повторной отправки после изменения роли сотрудника.
const ADMIN_PUSH_RECIPIENT = "u.active=1 AND (u.role='owner' OR
  (u.role='manager' AND EXISTS(SELECT 1 FROM json_each(u.permissions) WHERE value='leads')))";
function admin_notify_event($id,$title) {
  $key=bin2hex(random_bytes(12));
  q("INSERT INTO outbound_events(lead_id,title,kind,target,delivery_key) SELECT ?,?,'push',a.id,? FROM admin_push a JOIN users u ON u.id=a.user_id WHERE ".ADMIN_PUSH_RECIPIENT,[$id,$title,$key]);
  if (setting_raw('tg_chat') && setting_raw('tg_bot')) q_ins('outbound_events',['lead_id'=>$id,'title'=>$title,'kind'=>'tg','target'=>0]);
}
function deliver_admin_events() {
  foreach(q_all('SELECT * FROM outbound_events ORDER BY id LIMIT 40') as $e) {
    $id=(int)$e['lead_id'];$title=$e['title'].' №'.lead_number($id);
    $url=site_url('/admin/leads/'.$id);$ok=false;
    if ($e['kind']==='push') {
      $sub=q_one('SELECT a.* FROM admin_push a JOIN users u ON u.id=a.user_id WHERE a.id=? AND '.ADMIN_PUSH_RECIPIENT,[$e['target']]);
      $key=$e['delivery_key'] ?: bin2hex(random_bytes(12));
      if (!$e['delivery_key']) q('UPDATE outbound_events SET delivery_key=? WHERE id=?',[$key,$e['id']]);
      $status=!$sub ? 410 : (push_ready() ? push_send_sub($sub,['title'=>$title,'url'=>$url,'tag'=>'avtom-'.$key]) : 0);
      $ok=($status>=200 && $status<300) || in_array($status,[404,410],true);
    } else {
      if (!tg_token() || !setting_raw('tg_chat')) $ok=true;
      else {
        $r=tg_send($title.PHP_EOL.$url);
        $ok=!empty($r['ok']);
        setting_save('tg_last',['at'=>date('Y-m-d H:i:s'),'ok'=>$ok,'error'=>$ok?'':tg_human_error($r)]);
      }
    }
    if ($ok || $e['attempt']>=7) q('DELETE FROM outbound_events WHERE id=?',[$e['id']]);
    else q('UPDATE outbound_events SET attempt=attempt+1 WHERE id=?',[$e['id']]);
  }
}

/* ---------- Telegram: бот владельца присылает номер заявки и ссылку (без имени, телефона и текста клиента) ---------- */
function tg_token(): string { return (string)mail_secret_dec(setting_raw('tg_bot') ?: ''); }
function tg_api(string $token, string $method, array $params = []): array {
  if (!function_exists('curl_init')) return ['ok' => false, 'description' => 'На хостинге нет cURL'];
  $ch = curl_init(rtrim((string)(cfg('telegram_api') ?: 'https://api.telegram.org'), '/') . '/bot' . $token . '/' . $method); // telegram_api — только для проверки на тестовом сервере
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 6]);
  $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  if ($raw === false || $raw === '') return ['ok' => false, 'description' => 'NET: ' . $err];
  $j = json_decode((string)$raw, true);
  return is_array($j) ? $j : ['ok' => false, 'description' => 'HTTP ' . $code];
}
function tg_human_error(array $r): string {
  $d = (string)($r['description'] ?? '');
  return match (true) {
    str_starts_with($d, 'NET:') => 'Сервер сайта не смог связаться с Telegram (' . trim(substr($d, 4)) . '). Если повторяется — попросите хостинг открыть доступ к api.telegram.org.',
    stripos($d, 'chat not found') !== false => 'Бот не видит этот чат. Откройте бота в Telegram и нажмите «Старт» (или добавьте бота в группу), затем выберите чат снова.',
    stripos($d, 'Unauthorized') !== false || $d === 'Not Found' || (int)($r['error_code'] ?? 0) === 404 => 'Ключ бота не подходит. Скопируйте его в @BotFather заново: команда /mybots → ваш бот → API Token.',
    stripos($d, 'blocked by the user') !== false => 'Бот заблокирован в Telegram. Откройте бота, разблокируйте его и нажмите «Старт».',
    stripos($d, 'kicked') !== false || stripos($d, 'not a member') !== false => 'Бота удалили из группы. Добавьте его в группу снова.',
    stripos($d, 'not enough rights') !== false || stripos($d, 'have no rights') !== false => 'В группе боту запрещено писать. Разрешите ему отправлять сообщения в настройках группы.',
    stripos($d, 'webhook') !== false => 'Этот бот уже подключён к другой программе (вебхук). Создайте для сайта отдельного бота в @BotFather.',
    stripos($d, 'Too Many Requests') !== false => 'Telegram просит подождать минуту — слишком много запросов.',
    default => 'Telegram ответил: ' . ($d !== '' ? $d : 'неизвестная ошибка') . '.',
  };
}
function tg_send(string $text): array {
  $token = tg_token(); $chat = (string)setting_raw('tg_chat');
  $r = tg_api($token, 'sendMessage', ['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true]);
  $to = $r['parameters']['migrate_to_chat_id'] ?? null; // группа стала супергруппой — у неё новый номер
  if (empty($r['ok']) && $to) { setting_save('tg_chat', (string)$to); $r = tg_api($token, 'sendMessage', ['chat_id' => (string)$to, 'text' => $text, 'disable_web_page_preview' => true]); }
  return $r;
}
/** Чаты, где бот получил сообщение или куда его добавили */
function tg_find_chats(string $token): array {
  $r = tg_api($token, 'getUpdates', ['limit' => 100, 'timeout' => 0, 'allowed_updates' => ['message', 'my_chat_member', 'channel_post']]);
  if (empty($r['ok'])) throw new RuntimeException(tg_human_error($r));
  $out = [];
  foreach (array_reverse($r['result'] ?? []) as $u) {
    $c = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? $u['channel_post']['chat'] ?? null;
    if (!$c || isset($out[(string)$c['id']])) continue;
    if (isset($u['my_chat_member']) && in_array($u['my_chat_member']['new_chat_member']['status'] ?? '', ['left', 'kicked'], true)) continue;
    $name = $c['type'] === 'private' ? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) . (!empty($c['username']) ? ' (@' . $c['username'] . ')' : '') : (string)($c['title'] ?? '');
    $out[(string)$c['id']] = ['id' => (string)$c['id'], 'type' => $c['type'], 'name' => $name !== '' ? $name : 'Чат ' . $c['id']];
  }
  return array_values($out);
}
function tg_chat_kind(string $type): string { return ['private' => 'личные сообщения', 'group' => 'группа', 'supergroup' => 'группа', 'channel' => 'канал'][$type] ?? $type; }
