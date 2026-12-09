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
function admin_notify_event($id,$title) {
  $key=bin2hex(random_bytes(12));
  q("INSERT INTO outbound_events(lead_id,title,kind,target,delivery_key) SELECT ?,?,'push',a.id,? FROM admin_push a JOIN users u ON u.id=a.user_id WHERE u.active=1",[$id,$title,$key]);
  if (setting_raw('tg_chat') && setting_raw('tg_bot')) q_ins('outbound_events',['lead_id'=>$id,'title'=>$title,'kind'=>'tg','target'=>0]);
}
function deliver_admin_events() {
  foreach(q_all('SELECT * FROM outbound_events ORDER BY id LIMIT 40') as $e) {
    $id=(int)$e['lead_id'];$title=$e['title'].' №'.lead_number($id);
    $url=site_url('/admin/leads/'.$id);$ok=false;
    if ($e['kind']==='push') {
      $sub=q_one('SELECT a.* FROM admin_push a JOIN users u ON u.id=a.user_id WHERE a.id=? AND u.active=1',[$e['target']]);
      $key=$e['delivery_key'] ?: bin2hex(random_bytes(12));
      if (!$e['delivery_key']) q('UPDATE outbound_events SET delivery_key=? WHERE id=?',[$key,$e['id']]);
      $status=!$sub ? 410 : (push_ready() ? push_send_sub($sub,['title'=>$title,'url'=>$url,'tag'=>'avtom-'.$key]) : 0);
      $ok=($status>=200 && $status<300) || in_array($status,[404,410],true);
    } else {
      $bot=mail_secret_dec(setting_raw('tg_bot'));$chat=setting_raw('tg_chat');
      if (!$bot || !$chat) $ok=true;
      else {
        $ch=curl_init('https://api.telegram.org/bot'.$bot.'/sendMessage');
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['chat_id'=>$chat,'text'=>$title.PHP_EOL.$url]),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>6]);
        $ok=!empty(json_decode(curl_exec($ch) ?: '{}',true)['ok']);curl_close($ch);
      }
    }
    if ($ok || $e['attempt']>=7) q('DELETE FROM outbound_events WHERE id=?',[$e['id']]);
    else q('UPDATE outbound_events SET attempt=attempt+1 WHERE id=?',[$e['id']]);
  }
}
