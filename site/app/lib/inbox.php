<?php
if (!defined('AVTOM')) exit;

function inbox_body($box,$uid,$part,$section='') {
  if (strtolower($part->disposition ?? '')==='attachment') return '';
  if (!empty($part->parts)) {
    foreach ($part->parts as $index=>$child) {
      $body=inbox_body($box,$uid,$child,($section===''?'':$section.'.').($index+1));
      if ($body!=='') return $body;
    }
    return '';
  }
  $sub=strtolower($part->subtype ?? '');
  if ($part->type!==0 || !in_array($sub,['plain','html'],true) || $part->bytes>512000) return '';
  $body=imap_fetchbody($box,$uid,$section ?: '1',FT_UID|FT_PEEK);
  if ($body===false) throw new RuntimeException('IMAP: не удалось прочитать письмо.');
  if ($part->encoding===3) $body=base64_decode($body);
  if ($part->encoding===4) $body=quoted_printable_decode($body);
  foreach ($part->parameters ?? [] as $param) if (strcasecmp($param->attribute,'charset')===0) {
    try { $body=mb_convert_encoding($body,'UTF-8',$param->value); } catch(ValueError $e) {}
  }
  if ($sub==='html') $body=html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i',"\n",$body)),ENT_QUOTES,'UTF-8');
  return trim(mb_substr($body,0,8000));
}

function inbox_python($cfg,$host) {
  $proc=proc_open(['python3',APP_DIR.'/jobs/inbox_reader.py'],[['pipe','r'],['pipe','w'],['file','/dev/null','a']],$pipes);
  if (!is_resource($proc)) throw new RuntimeException('Для чтения почты требуется PHP IMAP или Python 3.');
  fwrite($pipes[0],json_encode(['host'=>$host,'user'=>$cfg['user'],'pass'=>$cfg['pass'],'cursor'=>setting_raw('inbox_cursor')]));
  fclose($pipes[0]);
  $batch=json_decode(stream_get_contents($pipes[1]),true);fclose($pipes[1]);
  if (proc_close($proc)!==0 || !isset($batch['valid'],$batch['uid'],$batch['messages'])) throw new RuntimeException('Не удалось получить письма через IMAP TLS.');
  foreach ($batch['messages'] as $msg) {
    $id=inbox_reply_lead($msg['sender'],$msg['refs'] ?? [],$msg['tag']);
    if ($id) inbox_store($cfg['user'],$batch['valid'],$msg['uid'],$id,$msg['sender'],$msg['body']);
  }
  foreach ($batch['failures'] ?? [] as $report) inbox_delivery_failure($report);
  setting_save('inbox_cursor',['valid'=>$batch['valid'],'uid'=>$batch['uid']]);
}
function inbox_reply_lead(string $sender, array $refs, string $legacy): int {
  if (!filter_var($sender,FILTER_VALIDATE_EMAIL)) return 0;
  foreach (array_slice($refs,0,24) as $ref) {
    if (!filter_var($ref,FILTER_VALIDATE_EMAIL)) continue;
    $row=q_one('SELECT lead_id,recipient FROM lead_mail_delivery WHERE message_id=?',[$ref]);
    if (!$row) continue;
    return strcasecmp($sender,$row['recipient'])===0 ? (int)$row['lead_id'] : 0;
  }
  if (preg_match('~\[AVM-(\d+)-[0-9a-f]{16}\]~',$legacy,$match) && hash_equals(lead_thread_tag($match[1]),$match[0])) {
    $id=(int)$match[1];
    if (strcasecmp($sender,(string)q_val('SELECT email FROM leads WHERE id=?',[$id]))===0) return $id;
  }
  return 0;
}

function inbox_delivery_failure(array $report): void {
  $messageId=(string)($report['message_id'] ?? '');
  $recipient=(string)($report['recipient'] ?? '');
  $status=(string)($report['status'] ?? '');
  if (!filter_var($messageId,FILTER_VALIDATE_EMAIL) || !filter_var($recipient,FILTER_VALIDATE_EMAIL) || !preg_match('~^5\.\d{1,3}\.\d{1,3}$~D',$status)) return;
  $expected=(string)q_val('SELECT recipient FROM lead_mail_delivery WHERE message_id=?',[$messageId]);
  if (strcasecmp($recipient,$expected)!==0) return;
  lead_mail_failed($messageId,$status.(!empty($report['diagnostic']) ? PHP_EOL.$report['diagnostic'] : ''));
}

function inbox_fields(string $raw): array {
  $out=[];
  $raw=preg_replace('~\r?\n[ \t]+~',' ',$raw);
  foreach (preg_split('~\r?\n~',$raw) as $line) {
    if (!str_contains($line,':')) continue;
    [$name,$value]=explode(':',$line,2);
    $out[strtolower($name)]=trim($value);
  }
  return $out;
}

function inbox_native_report($box,int $uid,$structure): void {
  $id='';
  $reports=[];
  foreach ($structure->parts ?? [] as $i=>$part) {
    $section=(string)($i+1);
    switch (strtolower($part->subtype ?? '')) {
      case 'delivery-status':
        $data=(string)imap_fetchbody($box,$uid,$section,FT_UID|FT_PEEK);
        foreach (preg_split('~\r?\n\r?\n~',$data) as $block) $reports[]=inbox_fields($block);
        break;
      case 'rfc822':
        $original=(string)imap_fetchbody($box,$uid,$section.'.0',FT_UID|FT_PEEK);
        $id=trim(inbox_fields($original)['message-id'] ?? ''," <>\t");
        break;
      case 'rfc822-headers':
        $original=(string)imap_fetchbody($box,$uid,$section,FT_UID|FT_PEEK);
        if ($part->encoding===3) $original=(string)base64_decode($original);
        if ($part->encoding===4) $original=quoted_printable_decode($original);
        $id=trim(inbox_fields($original)['message-id'] ?? ''," <>\t");
        break;
    }
  }
  foreach ($reports as $report) {
    if (strtolower($report['action'] ?? '')!=='failed') continue;
    $recipient=explode(';',$report['original-recipient'] ?? $report['final-recipient'] ?? '',2)[1] ?? '';
    inbox_delivery_failure(['message_id'=>$id,'recipient'=>trim($recipient," <>\t"),'status'=>$report['status'] ?? '',
      'diagnostic'=>$report['diagnostic-code'] ?? '']);
  }
}

function inbox_store($account,$valid,$uid,$id,$email,$body) {
  $key=hash('sha256',$account.'/'.$valid.'/'.$uid);
  $db=db();$db->beginTransaction();
  try {
    if(q('INSERT OR IGNORE INTO inbox_messages VALUES(?,?)',[$key,$id])->rowCount()) {
      q_ins('lead_events',['lead_id'=>$id,'at'=>now(),'user_name'=>$email,'text'=>"Входящее письмо\n".($body ?: 'Откройте письмо в почтовом ящике для просмотра вложений.')]);
      admin_notify_event($id,'Ответ клиента');
    }
    $db->commit();
  } catch(Throwable $e){$db->rollBack();throw $e;}
}
function inbox_sync() {
  $cfg=mail_conf();
  if (!$cfg['user'] || !$cfg['pass']) return;
  $host=cfg('imap_host') ?: $cfg['host'];
  if (!preg_match('~^[a-z0-9.-]+$~iD',$host)) throw new RuntimeException('Некорректный адрес сервера IMAP.');
  if (!function_exists('imap_open')) {
    if (!function_exists('proc_open')) throw new RuntimeException('Для входящих включите расширение PHP IMAP.');
    inbox_python($cfg,$host);return;
  }
  $mailbox='{'.$host.':993/imap/ssl}INBOX';
  imap_timeout(IMAP_OPENTIMEOUT,6);imap_timeout(IMAP_READTIMEOUT,10);
  $box=@imap_open($mailbox,$cfg['user'],$cfg['pass'],OP_READONLY,1,['DISABLE_AUTHENTICATOR'=>'GSSAPI']);
  if (!$box) throw new RuntimeException('Не удалось открыть входящие через IMAP TLS.');
  try {
    $info=imap_status($box,$mailbox,SA_UIDVALIDITY|SA_UIDNEXT);
    if (!$info) throw new RuntimeException('IMAP не вернул статус ящика.');
    $state=setting_raw('inbox_cursor') ?: [];
    $last=$state && $state['valid']==$info->uidvalidity ? (int)$state['uid'] : 0;
    $lastAvailable=(int)$info->uidnext-1;
    if ($last>=$lastAvailable) return;
    $end=min($lastAvailable,$last+200);
    $headers=imap_fetch_overview($box,($last+1).':'.$end,FT_UID);
    if ($headers===false) throw new RuntimeException('Не удалось получить заголовки писем.');
    foreach ($headers as $head) {
      $uid=(int)$head->uid;
      $subject=mb_decode_mimeheader($head->subject ?? '');
      $raw=imap_fetchheader($box,$uid,FT_UID);
      if ($raw===false) throw new RuntimeException('IMAP: не удалось прочитать заголовок.');
      $fields=inbox_fields($raw);
      $report=str_starts_with(strtolower($fields['content-type'] ?? ''),'multipart/report');
      if ($report) {
        if (($head->size ?? 0)<=512000) {
          $structure=imap_fetchstructure($box,$uid,FT_UID);
          if (!$structure) throw new RuntimeException('Не удалось получить отчёт о доставке.');
          inbox_native_report($box,$uid,$structure);
        }
        continue;
      }
      if (strtolower($fields['auto-submitted'] ?? 'no')!=='no') continue;
      preg_match_all('~<([^<>\s]+@[^<>\s]+)>~',$fields['in-reply-to'] ?? '',$direct);
      preg_match_all('~<([^<>\s]+@[^<>\s]+)>~',$fields['references'] ?? '',$parents);
      $refs=array_values(array_unique(array_merge($direct[1],array_reverse($parents[1]))));
      $key=hash('sha256',$cfg['user'].'/'.$info->uidvalidity.'/'.$uid);
      if (q_val('SELECT 1 FROM inbox_messages WHERE message_key=?',[$key])) continue;
      $sender=imap_rfc822_parse_adrlist($head->from ?? '','');
      $email=($sender[0]->mailbox ?? '').'@'.($sender[0]->host ?? '');
      $id=inbox_reply_lead($email,$refs,$subject);
      if (!$id) continue;
      $structure=imap_fetchstructure($box,$uid,FT_UID);
      if (!$structure) throw new RuntimeException('Не удалось получить структуру письма.');
      $body=inbox_body($box,$uid,$structure) ?: 'В письме нет текстовой части. Откройте его в почтовом ящике.';
      inbox_store($cfg['user'],$info->uidvalidity,$uid,$id,$email,$body);
    }
    setting_save('inbox_cursor',['valid'=>$info->uidvalidity,'uid'=>$end]);
  } finally {imap_close($box);}
}
