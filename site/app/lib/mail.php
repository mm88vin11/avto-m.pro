<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/* ---------- почта на домене (30.11) ----------
   Адрес ящика и пароль вводятся в админке: «Настройки» → «Почта на домене». Пароль хранится в базе зашифрованным
   (ключ — файл в папке данных), в форму обратно не выводится. Значения из app/config.php, если заполнены, важнее админки.
   Сервер по умолчанию — почта рег.ру (mail.hosting.reg.ru): сначала порт 465 с SSL, если не вышло — 587 со STARTTLS */
function mail_key() { return hash('sha256', 'avtom-mail|' . secret_salt(), true); }
function mail_secret_enc($plain) {
  if ($plain === '') return '';
  if (function_exists('openssl_encrypt')) { $iv = random_bytes(12); $tag = ''; $c = openssl_encrypt($plain, 'aes-256-gcm', mail_key(), OPENSSL_RAW_DATA, $iv, $tag); if ($c !== false) return 'g1:' . base64_encode($iv . $tag . $c); }
  return 'b0:' . base64_encode($plain);
}
function mail_secret_dec($v) {
  $v = (string)$v;
  if (strpos($v, 'g1:') === 0 && function_exists('openssl_decrypt')) { $r = base64_decode(substr($v, 3)); $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', mail_key(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16)); return $p === false ? '' : $p; }
  if (strpos($v, 'b0:') === 0) return (string)base64_decode(substr($v, 3));
  return '';
}
/** Действующие настройки почты: config.php → админка → по умолчанию */
function mail_conf() {
  static $c = null; if ($c !== null) return $c;
  $m = setting_raw('mail') ?: [];
  $user = cfg('smtp_user') ?: ($m['user'] ?? '');
  $pass = cfg('smtp_pass') ?: mail_secret_dec($m['pass'] ?? '');
  $host = cfg('smtp_host') ?: ($m['host'] ?? '') ?: ($user && $pass ? 'mail.hosting.reg.ru' : '');
  $port = cfg('smtp_host') ? (int)cfg('smtp_port', 465) : (int)($m['port'] ?? 0);
  $secure = cfg('smtp_host') ? cfg('smtp_secure', 'ssl') : ($port === 587 ? 'tls' : ($port === 465 ? 'ssl' : 'auto'));
  return $c = ['host' => $host, 'port' => $port, 'secure' => $secure, 'user' => $user, 'pass' => $pass, 'from' => cfg('mail_from') ?: ($m['from'] ?? '') ?: $user, 'name' => cfg('mail_from_name') ?: ($m['name'] ?? '') ?: 'Сайт AVTO-M', 'src' => cfg('smtp_host') ? 'config' : (($m['user'] ?? '') ? 'admin' : '')];
}

/**
 * Отправка письма через SMTP (почта на домене). Без SMTP — через mail() хостинга.
 * Возвращает null при успехе или текст ошибки.
 */
function mail_message_id(): string {
  $domain = parse_url((string)cfg('site_url'), PHP_URL_HOST) ?: 'avto-m.pro';
  return bin2hex(random_bytes(16)) . '@' . $domain;
}

function mail_brand_html(string $html): string {
  $logo = h(rtrim((string)cfg('site_url'), '/') . '/assets/img/mail-logo.png');
  return '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
    . '<body><div style="max-width:620px;margin:0 auto;padding:20px 16px;font:16px/1.55 Arial,sans-serif;">'
    . '<div style="margin:0 0 18px;padding:0 0 14px;border-bottom:1px solid #dbe4ef;">'
    . '<img src="' . $logo . '" width="165" height="51" alt="Auto‑M" style="display:block;max-width:100%;height:auto;background:#fff;"></div>'
    . $html . '</div></body></html>';
}

// Limit each RFC 2047 encoded word to 68 ASCII characters, without cutting UTF-8.
function mail_header_utf8(string $text, bool $fold=true): string {
  $parts=[];
  while ($text!=='') {
    $part=mb_strcut($text,0,42,'UTF-8');
    if ($part==='') break;
    $parts[]='=?UTF-8?B?'.base64_encode($part).'?=';
    $text=substr($text,strlen($part));
  }
  return implode($fold?"\r\n ":' ',$parts);
}

function mail_send($to, $subject, $html, $text = '', $replyTo = '', $messageId = '', ?bool &$submitted=null) {
  $submitted=false;
  $to = array_values(array_filter(array_map('trim', is_array($to) ? $to : preg_split('~[,;\s]+~', (string)$to)), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
  if (!$to) return 'Не указан адрес получателя.';
  $mc = mail_conf();
  $from = $mc['from'] ?: 'noreply@' . (parse_url(cfg('site_url'), PHP_URL_HOST) ?: 'localhost');
  if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return 'Некорректный адрес отправителя.';
  $messageId = $messageId && filter_var($messageId, FILTER_VALIDATE_EMAIL) ? $messageId : mail_message_id();
  $fromName = $mc['name'];
  $text = $text ?: trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</tr>', '</h2>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
  $html = mail_brand_html($html);
  $b = 'b' . bin2hex(random_bytes(8));
  $enc = fn($s) => mail_header_utf8((string)$s,!empty($mc['host']));
  $headers = [
    'Date: ' . date('r'),
    'From: ' . $enc($fromName) . ' <' . $from . '>',
    'To: ' . implode(', ', $to),
    'Subject: ' . $enc($subject),
    'Message-ID: <' . $messageId . '>',
    'MIME-Version: 1.0',
    'Content-Type: multipart/alternative; boundary="' . $b . '"',
  ];
  if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = 'Reply-To: ' . $replyTo;
  $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text))
    . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";

  if (!$mc['host']) {
    $hdr = array_values(array_filter($headers, fn($x) => !preg_match('~^(To|Subject):~', $x)));
    $submitted=true;
    $ok = @mail(implode(', ', $to), $enc($subject), $body, implode("\r\n", $hdr), '-f' . $from);
    return $ok ? null : 'хостинг не отправил письмо — укажите ящик и пароль в «Настройки» → «Почта на домене».';
  }
  return smtp_send($from, $to, implode("\r\n", $headers) . "\r\n\r\n" . $body,$submitted);
}

function smtp_send($from, array $to, $data, ?bool &$submitted=null) {
  $mc = mail_conf();
  // «авто»: сначала 465 с SSL, при неудаче соединения — 587 со STARTTLS (у рег.ру работают оба)
  $tries = $mc['secure'] === 'auto' ? [[465, 'ssl'], [587, 'tls']] : [[$mc['port'] ?: 465, $mc['secure']]];
  $last = 'не удалось подключиться';
  foreach ($tries as [$port, $secure]) {
    $r = smtp_try($mc, $port, $secure, $from, $to, $data,$submitted);
    if ($r === null) return null;
    $last = $r;
    if (strpos($r, 'Нет соединения') !== 0) return $r; // соединились, но сервер отказал — другой порт не поможет
  }
  return $last;
}
// A timeout, EOF or unfinished continuation is never a successful SMTP reply.
// Return only local text and status codes. A remote server may echo private data.
function smtp_read_status($fp, $expect): ?string {
  $code=null;
  for ($n=0;$n<64;$n++) {
    $line=fgets($fp,1025);
    if ($line===false || !preg_match('/^([2-5][0-9]{2})(?:([ -])[^\r\n]*)?\r?\n$/D',$line,$m) ||
        ($code!==null && $code!==(int)$m[1])) return 'неполный ответ сервера';
    $code=(int)$m[1];
    if (($m[2]??'')==='-') continue;
    return in_array($code,(array)$expect,true)?null:"отказ ($code)";
  }
  return 'неполный ответ сервера';
}

function smtp_try($mc, $port, $secure, $from, array $to, $data, ?bool &$submitted=null) {
  $host = $mc['host'];
  $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
  $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
  if (!$fp) return "Нет соединения с почтовым сервером $host:$port ($errstr)";
  stream_set_timeout($fp, 20);
  $cmd = function ($c, $expect) use ($fp) {
    if ($c!==null) {
      $remaining=$c."\r\n";
      while ($remaining!=='') {
        $written=@fwrite($fp,$remaining);
        if (!$written) return 'ошибка соединения';
        $remaining=substr($remaining,$written);
      }
    }
    return smtp_read_status($fp,$expect);
  };
  $ehlo = 'EHLO ' . (parse_url(cfg('site_url'), PHP_URL_HOST) ?: 'localhost');
  if ($e = $cmd(null, 220)) return "SMTP: $e";
  if ($e = $cmd($ehlo, 250)) return "SMTP EHLO: $e";
  if ($secure === 'tls') {
    if ($e = $cmd('STARTTLS', 220)) return "SMTP STARTTLS: $e";
    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'SMTP: не удалось включить шифрование';
    if ($e = $cmd($ehlo, 250)) return "SMTP EHLO: $e";
  }
  if ($mc['user']) {
    if ($e = $cmd('AUTH LOGIN', 334)) return "SMTP AUTH: $e";
    if ($e = $cmd(base64_encode($mc['user']), 334)) return "SMTP AUTH: $e";
    if ($e = $cmd(base64_encode($mc['pass']), 235)) return 'неверный адрес ящика или пароль почты';
  }
  if ($e = $cmd("MAIL FROM:<$from>", 250)) return "SMTP MAIL FROM: $e";
  foreach ($to as $rcpt) if ($e = $cmd("RCPT TO:<$rcpt>", [250, 251])) return "SMTP RCPT: $e";
  if ($e = $cmd('DATA', 354)) return "SMTP DATA: $e";
  $data = preg_replace('~^\.~m', '..', str_replace(["\r\n", "\n"], ["\n", "\r\n"], $data));
  $submitted=true;
  if ($e = $cmd($data . "\r\n.", 250)) return "SMTP: письмо не принято: $e";
  $cmd('QUIT', 221);
  fclose($fp);
  return null;
}
