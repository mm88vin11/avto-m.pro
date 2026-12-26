<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function lead_kinds() {
  return [
    'availability' => 'Уточнить наличие',
    'cart' => 'Заявка из корзины',
    'pick' => 'Помощь с подбором',
    'vin' => 'Подбор по VIN или номеру кузова',
    'question' => 'Вопрос',
    'partner' => 'Сотрудничество',
    'support' => 'Обращение в поддержку',
  ];
}

/** Виды заявок, где VIN или номер кузова обязателен */
function lead_vin_kinds() { return ['availability', 'cart', 'pick', 'vin', 'question']; }

/** VIN (17 знаков) или номер кузова японских машин (FRAME, например GX110-6012345): заглавными, без пробелов. null — неверный */
function vin_norm($s) {
  $v = strtoupper(preg_replace('~[\s]+~u', '', (string)$s));
  $v = strtr($v, ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y']);
  $v = str_replace(['а', 'в', 'е', 'к', 'м', 'н', 'о', 'р', 'с', 'т', 'х', 'у'], ['A', 'B', 'E', 'K', 'M', 'H', 'O', 'P', 'C', 'T', 'X', 'Y'], $v);
  if ($v === '') return '';
  if (preg_match('~^[A-HJ-NPR-Z0-9]{17}$~', $v)) return $v;              // VIN
  if (preg_match('~^[A-Z0-9]{2,9}-?[0-9]{4,8}$~', $v)) return $v;        // номер кузова (FRAME)
  return null;
}

/** Телефон в виде +7 XXX XXX-XX-XX или null */
function phone_norm($p) {
  $d = preg_replace('~\D~', '', (string)$p);
  if (strlen($d) === 11 && ($d[0] === '8' || $d[0] === '7')) $d = substr($d, 1);
  elseif (strlen($d) !== 10) return null;
  if (!preg_match('~^[3-9]~', $d)) return null;
  return '+7 ' . substr($d, 0, 3) . ' ' . substr($d, 3, 3) . '-' . substr($d, 6, 2) . '-' . substr($d, 8, 2);
}

/**
 * Проверка и сохранение заявки. $in — данные формы. Возвращает ['ok'=>true,'id'=>..] или ['ok'=>false,'errors'=>[поле=>текст]].
 * Сервер проверяет обязательные поля, телефон, состав запроса и совместимость указанных деталей с указанной машиной.
 */
function lead_number($id) {
  $row=q_one('SELECT day,seq FROM lead_numbers WHERE lead_id=?',[$id]);
  return $row ? date('jmy',strtotime($row['day'])).'-'.$row['seq'] : (string)$id;
}
function lead_thread_tag($id) {
  return '[AVM-'.$id.'-'.substr(hash_hmac('sha256',(string)$id,secret_salt()),0,16).']';
}
/** Record a failed attempt once and keep its history and notifications in sync. */
function lead_mail_failed(string $messageId, string $detail): bool {
  $db=db();
  $db->beginTransaction();
  try {
    $updated=q("UPDATE lead_mail_delivery SET state='failed' WHERE message_id=? AND state IN ('pending','accepted')",[$messageId]);
    if (!$updated->rowCount()) { $db->commit(); return false; }
    $id=(int)q_val('SELECT lead_id FROM lead_mail_delivery WHERE message_id=?',[$messageId]);
    $detail=preg_replace('~https?://\S+|[^\s<>]+@[^\s<>]+~u','[ссылка или адрес]',trim($detail));
    $event=q_ins('lead_events',['lead_id'=>$id,'at'=>now(),'user_name'=>'Почтовый сервер',
      'text'=>'Ответ не доставлен'.($detail ? PHP_EOL.mb_substr($detail,0,300) : '')]);
    q_ins('lead_mail_alerts',['event_id'=>$event]);
    admin_notify_event($id,'Письмо не доставлено по заявке');
    $db->commit();
    return true;
  } catch(Throwable $e) {
    $db->rollBack();
    throw $e;
  }
}
function lead_page_path($value): string {
  if (!is_string($value) || mb_strlen($value)>300 || !str_starts_with($value,'/') ||
      str_starts_with($value,'//') || str_contains($value,chr(92)) || preg_match('~[\x00-\x20\x7f]~',$value)) return '';
  return $value;
}

function lead_create(array $in) {
  $errors = [];
  $kind = array_key_exists($in['kind'] ?? '', lead_kinds()) ? $in['kind'] : 'question';
  $name = trim(mb_substr(strip_tags((string)($in['name'] ?? '')), 0, 80));
  $phone = phone_norm($in['phone'] ?? '');
  $email = trim(mb_substr((string)($in['email'] ?? ''), 0, 120));
  $comment = trim(mb_substr(strip_tags((string)($in['comment'] ?? '')), 0, 2000));
  $carText = trim(mb_substr(strip_tags((string)($in['car'] ?? '')), 0, 200));
  $company = trim(mb_substr(strip_tags((string)($in['company'] ?? '')), 0, 120));
  $vin = vin_norm($in['vin'] ?? '');

  if ($name === '') $errors['name'] = 'Как к вам обращаться?';
  if (!$phone) $errors['phone'] = 'Проверьте номер: нужно 10 цифр после +7.';
  if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Проверьте адрес почты.';
  if (empty($in['privacy'])) $errors['privacy'] = 'Подтвердите принятие политики конфиденциальности.';
  if (empty($in['consent'])) $errors['consent'] = 'Нужно согласие на обработку персональных данных.';
  if ($kind === 'partner' && $company === '') $errors['company'] = 'Укажите компанию или сервис.';
  if ($kind === 'support' && $comment === '') $errors['comment'] = 'Опишите, что случилось, — так поможем быстрее.';
  if ($vin === null) $errors['vin'] = 'VIN — 17 латинских букв и цифр (без I, O, Q). Номер кузова — как в документах, например GX110-6012345.';
  // VIN или номер кузова обязателен во всех заявках про детали (решение заказчика 02.12): без него не проверить применимость
  if (in_array($kind, lead_vin_kinds(), true) && $vin === '') $errors['vin'] = 'Укажите VIN-номер или номер кузова — он есть в свидетельстве о регистрации (СТС).';
  if ($kind === 'pick' && $carText === '' && $comment === '' && !$vin) $errors['car'] = 'Напишите марку, модель и год или VIN-номер.';

  // состав запроса: только существующие опубликованные товары
  $requested = (array)($in['items'] ?? []);
  $quantities = $items = [];
  foreach (array_slice($requested, 0, 50) as $it) {
    $id = (int)(is_array($it) ? ($it['id'] ?? 0) : $it);
    $quantities[$id] = max(1, min(99, (int)(is_array($it) ? ($it['qty'] ?? 1) : 1)));
  }
  $all = products_all(only: array_keys($quantities));
  foreach ($quantities as $id => $qty) {
    if (!isset($all[$id])) continue;
    $items[$id] = ['id' => $id, 'sku' => $all[$id]['sku'], 'name' => $all[$id]['name'], 'qty' => $qty];
  }
  if ($kind === 'cart' && count($requested) > 50) {
    $errors['items'] = 'В одной заявке до 50 разных товаров. Уберите лишние позиции.';
  } elseif ($kind === 'cart' && count($requested) !== count($items)) {
    $errors['items'] = 'Состав корзины изменился. Проверьте список товаров и отправьте заявку ещё раз.';
  } elseif (in_array($kind, ['availability', 'cart'], true) && !$items) {
    $errors['items'] = 'Список пуст или товары сняты с продажи — обновите страницу.';
  }

  // совместимость: если указана машина из подбора, отмечаем, что подходит, а что нет
  $car = null;
  if (!empty($in['car_make'])) $car = car_from_query(['make' => $in['car_make'], 'model' => $in['car_model'] ?? '', 'year' => $in['car_year'] ?? '', 'body' => $in['car_body'] ?? '', 'engine' => $in['car_engine'] ?? '']);
  if ($car) {
    foreach ($items as $id => &$it) $it['match'] = compat_match($all[$id], $car);
    unset($it);
    if ($carText === '') $carText = car_label($car);
  }
  if ($errors) return ['ok' => false, 'errors' => $errors];

  if (!rate_hit('lead:' . ip_hash(), 8, 3600)) return ['ok' => false, 'errors' => ['form' => 'Слишком много заявок подряд. Позвоните нам или попробуйте через час.']];

  $utm = [];
  foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'yclid'] as $k) if (!empty($in[$k])) $utm[$k] = mb_substr((string)$in[$k], 0, 100);
  if ($company !== '') $comment = 'Компания: ' . $company . ($comment !== '' ? "\n" . $comment : '');

  // спам по содержимому — сохраняем отменённой с пометкой, письмо не шлём (заявка видна в админке)
  $spam = spam_score([$comment, $carText], $name) >= 3;
  if ($spam) $comment = '[Похоже на спам — проверено автоматически] ' . $comment;
  $row = [
    'kind' => $kind, 'status' => $spam ? 'cancel' : 'new', 'name' => $name, 'phone' => $phone, 'email' => $email, 'car' => $carText, 'vin' => $vin ?: null, 'comment' => $comment,
    'items' => json_encode(array_values($items), JSON_UNESCAPED_UNICODE), 'page' => lead_page_path($in['page'] ?? null),
    'utm' => $utm ? json_encode($utm, JSON_UNESCAPED_UNICODE) : null, 'ip_hash' => ip_hash(), 'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250),
    'consent_at' => now(), 'consent_version' => site('consent_version'), 'created_at' => now(), 'updated_at' => now(),
  ];
  $columns=implode(',',array_keys($row));
  $marks=implode(',',array_fill(0,count($row),'?'));
  q("INSERT INTO leads(id,$columns) VALUES((SELECT COALESCE(MAX(lead_id),0)+1 FROM lead_numbers),$marks)",array_values($row));
  $id=(int)db()->lastInsertId();
  q_ins('lead_events', ['lead_id' => $id, 'at' => now(), 'user_name' => 'Сайт', 'text' => $spam ? 'Заявка создана, похожа на спам — письмо не отправлялось' : 'Заявка создана']);
  if ($spam) return ['ok' => true, 'id' => $id, 'number'=>lead_number($id)];
  admin_notify_event($id,'Новая заявка');
  $err = lead_notify($id);
  q('UPDATE leads SET mail_status = ? WHERE id = ?', [$err ? 'Ошибка: ' . mb_substr($err, 0, 200) : 'Отправлено ' . date('d.m H:i'), $id]);
  if ($err) log_err("lead #$id mail: $err");
  return ['ok' => true, 'id' => $id, 'number'=>lead_number($id)];
}

function lead_notify($id) {
  $l = q_one('SELECT * FROM leads WHERE id = ?', [$id]);
  if (!$l) return 'нет заявки';
  $kinds = lead_kinds();
  $items = json_decode($l['items'] ?: '[]', true);
  $row = fn($k, $v) => $v === '' || $v === null ? '' : '<tr><td style="padding:6px 12px 6px 0;color:#5b6b82;vertical-align:top;white-space:nowrap">' . h($k) . '</td><td style="padding:6px 0;color:#0e1a2b">' . $v . '</td></tr>';
  $list = '';
  foreach ($items as $it) {
    $m = isset($it['match']) ? ($it['match'] === 'yes' ? ' — подходит' : ($it['match'] === 'check' ? ' — уточнить совместимость' : ' — не подходит к указанной машине')) : '';
    $list .= '<li><b>' . h($it['sku']) . '</b> · ' . h($it['name']) . ' × ' . (int)$it['qty'] . h($m) . '</li>';
  }
  $admin = site_url('/admin/leads/' . $id);
  $html = '<div style="font:15px/1.5 Arial,sans-serif;color:#0e1a2b;max-width:620px">'
    . '<h2 style="margin:0 0 4px;font-size:20px">' . h($kinds[$l['kind']] ?? 'Заявка') . ' · №' . lead_number($id) . '</h2>'
    . '<p style="margin:0 0 16px;color:#5b6b82">' . h(ru_date($l['created_at'])) . '</p><table style="border-collapse:collapse">'
    . $row('Имя', h($l['name'])) . $row('Телефон', '<a href="' . h(phone_href($l['phone'])) . '">' . h($l['phone']) . '</a>')
    . $row('Почта', h($l['email'])) . $row('Автомобиль', h($l['car'])) . $row('VIN / кузов', h($l['vin'] ?? '')) . $row('Комментарий', nl2br(h($l['comment'])))
    . ($list ? $row('Детали', '<ul style="margin:0;padding-left:18px">' . $list . '</ul>') : '') . $row('Страница', h($l['page']))
    . '</table><p style="margin:20px 0 0"><a href="' . h($admin) . '" style="display:inline-block;background:#0a5cff;color:#fff;padding:10px 18px;border-radius:10px;text-decoration:none">Открыть в админке</a></p></div>';
  $subj = ($kinds[$l['kind']] ?? 'Заявка') . ' №' . lead_number($id) . ' — ' . $l['name'] . ', ' . $l['phone'];
  return mail_send(site('notify_emails'), $subj, $html, '', $l['email']);
}

function lead_status_label($s) { return site('lead_statuses')[$s] ?? $s; }
