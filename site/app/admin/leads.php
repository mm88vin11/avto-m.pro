<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sub = $a[1] ?? '';
$statuses = site('lead_statuses');
$kinds = lead_kinds();

if ($sub !== '' && ctype_digit($sub)) {
  $id = (int)$sub;
  $l = q_one('SELECT * FROM leads WHERE id = ?', [$id]) ?: redirect('/admin/leads');
  if (a_require_post()) {
    $u = admin_user();
    $act = $_POST['action'] ?? '';
    if ($act === 'status' && isset($statuses[$_POST['status'] ?? ''])) {
      if ($_POST['status'] !== $l['status']) { q('UPDATE leads SET status = ?, updated_at = ? WHERE id = ?', [$_POST['status'], now(), $id]); q_ins('lead_events', ['lead_id' => $id, 'at' => now(), 'user_name' => $u['name'], 'text' => 'Статус: ' . $statuses[$_POST['status']]]); }
      flash('Статус обновлён.');
    }
    if ($act === 'reply') {
      $message=trim((string)($_POST['reply'] ?? ''));
      $token=(string)($_POST['reply_token'] ?? '');
      if (!filter_var($l['email'], FILTER_VALIDATE_EMAIL) || $message==='' || mb_strlen($message)>8000) {
        flash('Проверьте адрес клиента и текст письма.','err');
      } elseif (!$token || !isset($_SESSION['reply_tokens'][$id][$token])) {
        flash('Форма уже отправлена. Проверьте историю заявки.','err');
      } else {
        unset($_SESSION['reply_tokens'][$id][$token]);
        $messageId=mail_message_id();
        q_ins('lead_mail_delivery',['message_id'=>$messageId,'lead_id'=>$id,'recipient'=>$l['email'],'state'=>'pending']);
        $error=mail_send($l['email'],'AVTO-M · Ответ на заявку №'.lead_number($id),nl2br(h($message)),$message,'',$messageId);
        if ($error) {
          lead_mail_failed($messageId,$error);
          $_SESSION['reply_retry'][$id]=$message;
          flash('Письмо не отправлено. Текст сохранён, подробности есть в уведомлениях.','err');
        } else {
          q('UPDATE lead_mail_delivery SET state=? WHERE message_id=? AND state=?',['accepted',$messageId,'pending']);
          unset($_SESSION['reply_retry'][$id]);
          q_ins('lead_events',['lead_id'=>$id,'at'=>now(),'user_name'=>$u['name'],'text'=>'Ответ на '.$l['email'].' принят SMTP-сервером'.PHP_EOL.$message]);
          flash('Ответ отправлен.');
        }
      }
    }
    if ($act === 'note' && trim($_POST['note'] ?? '') !== '') { q_ins('lead_events', ['lead_id' => $id, 'at' => now(), 'user_name' => $u['name'], 'text' => mb_substr(trim($_POST['note']), 0, 2000)]); flash('Заметка добавлена.'); }
    if ($act === 'resend') { $e = lead_notify($id); q('UPDATE leads SET mail_status = ? WHERE id = ?', [$e ? 'Ошибка: ' . mb_substr($e, 0, 200) : 'Отправлено ' . date('d.m H:i'), $id]); flash($e ? 'Письмо не ушло: ' . h($e) : 'Письмо отправлено повторно.', $e ? 'err' : 'ok'); }
    if ($act === 'delete' && is_owner()) { q('DELETE FROM leads WHERE id = ?', [$id]); flash('Заявка удалена.'); redirect('/admin/leads'); }
    redirect('/admin/leads/' . $id);
  }
  if ($l['status'] === 'new') { q("UPDATE leads SET status = 'work', updated_at = ? WHERE id = ?", [now(), $id]); q_ins('lead_events', ['lead_id' => $id, 'at' => now(), 'user_name' => admin_user()['name'], 'text' => 'Открыта — статус «В работе»']); $l['status'] = 'work'; }
  $items = json_decode($l['items'] ?: '[]', true);
  $leadPage=lead_page_path($l['page'] ?? null);
  $events = q_all('SELECT * FROM lead_events WHERE lead_id = ? ORDER BY id DESC', [$id]);
  $utm = json_decode($l['utm'] ?: '[]', true);
  a_head('Заявка №' . lead_number($id), '/leads');
  ?>
  <div class="a-page-head"><div><a class="a-back" href="/admin/leads"><?= a_icon('arrow-left') ?>Заявки</a><h1>Заявка №<?= h(lead_number($id)) ?> · <?= h($kinds[$l['kind']] ?? '') ?></h1><p class="a-muted"><?= h(ru_date($l['created_at'])) ?></p></div></div>
  <div class="a-edit-grid">
    <div class="a-edit-main">
      <section class="a-card">
        <div class="a-lead-contact">
          <div><small>Имя</small><b><?= h($l['name']) ?></b></div>
          <div><small>Телефон</small><b><a href="<?= h(phone_href($l['phone'])) ?>"><?= h($l['phone']) ?></a></b></div>
          <?php if ($l['email']): ?><div><small>Почта</small><b><a href="mailto:<?= h($l['email']) ?>"><?= h($l['email']) ?></a></b></div><?php endif; ?>
          <?php if ($l['car']): ?><div><small>Автомобиль</small><b><?= h($l['car']) ?></b></div><?php endif; ?>
          <?php if (!empty($l['vin'])): ?><div><small>VIN / номер кузова</small><b><?= h($l['vin']) ?> <button class="a-icon-btn" type="button" data-copy="<?= h($l['vin']) ?>" aria-label="Скопировать"><?= a_icon('copy') ?></button></b></div><?php endif; ?>
        </div>
        <div class="a-btns"><a class="a-btn a-btn-primary" href="<?= h(phone_href($l['phone'])) ?>"><?= a_icon('phone') ?>Позвонить</a><button class="a-btn a-btn-soft" type="button" data-copy="<?= h($l['phone']) ?>"><?= a_icon('copy') ?>Скопировать номер</button></div>
        <?php if ($l['comment']): ?><h3 class="a-sub">Комментарий</h3><p class="a-quote"><?= nl2br(h($l['comment'])) ?></p><?php endif; ?>
        <?php if ($items): ?><h3 class="a-sub">Детали</h3><table class="a-table"><thead><tr><th>Артикул</th><th>Товар</th><th>Кол-во</th><th>Совместимость</th></tr></thead><tbody>
          <?php foreach ($items as $it): $m = $it['match'] ?? null; ?><tr><td><b><?= h($it['sku']) ?></b></td><td><?php if (admin_can('products')): ?><a href="/admin/products/<?= (int)$it['id'] ?>"><?= h($it['name']) ?></a><?php else: ?><?= h($it['name']) ?><?php endif; ?></td><td><?= (int)$it['qty'] ?></td><td><?= $m === 'yes' ? '<span class="a-pill a-pill-ok">подходит</span>' : ($m === 'check' ? '<span class="a-pill a-pill-warn">уточнить</span>' : ($m === 'no' ? '<span class="a-pill a-pill-err">не подходит</span>' : '—')) ?></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?>
      </section>
      <?php if (filter_var($l['email'],FILTER_VALIDATE_EMAIL)):
        $replyToken=bin2hex(random_bytes(16));
        $_SESSION['reply_tokens'][$id]=array_slice($_SESSION['reply_tokens'][$id] ?? [],-3,null,true)+[$replyToken=>true]; ?>
      <form class="a-card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="reply_token" value="<?= h($replyToken) ?>">
        <h2>Ответить клиенту</h2><p><?= h(mail_conf()['from']) ?> → <?= h($l['email']) ?></p>
        <label>Сообщение<textarea name="reply" required rows="5" maxlength="8000" style="width:100%;box-sizing:border-box"><?= h($_SESSION['reply_retry'][$id] ?? '') ?></textarea></label>
        <button class="a-btn a-btn-primary" type="submit">Отправить ответ</button>
      </form><?php endif; ?>
      <section class="a-card">
        <h2>История</h2>
        <form class="a-note" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="note"><textarea name="note" rows="2" placeholder="Заметка: о чём договорились, когда перезвонить" aria-label="Заметка"></textarea><button class="a-btn a-btn-soft" type="submit">Добавить</button></form>
        <ul class="a-timeline"><?php foreach ($events as $e): ?><li><div><b><?= nl2br(h($e['text'])) ?></b><small><?= h(ru_date($e['at'])) ?> · <?= h($e['user_name']) ?></small></div></li><?php endforeach; ?></ul>
      </section>
    </div>
    <aside class="a-edit-side">
      <form class="a-card" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="status"><h2>Статус</h2>
        <div class="a-status-pick"><?php foreach ($statuses as $k => $v): ?><label class="a-chip a-chip-st a-st-<?= h($k) ?>"><input type="radio" name="status" value="<?= h($k) ?>"<?= $l['status'] === $k ? ' checked' : '' ?> onchange="this.form.submit()"><span><?= h($v) ?></span></label><?php endforeach; ?></div>
        <noscript><button class="a-btn a-btn-soft" type="submit">Сохранить</button></noscript>
      </form>
      <section class="a-card"><h2>Служебное</h2>
        <dl class="a-dl"><div><dt>Письмо</dt><dd><?= h($l['mail_status'] ?: '—') ?></dd></div><div><dt>Страница</dt><dd><?= $leadPage!=='' ? '<a href="' . h($leadPage) . '" target="_blank" rel="noopener">' . h(mb_strimwidth($leadPage, 0, 50, '…')) . '</a>' : '—' ?></dd></div>
          <?php foreach ($utm as $k => $v): ?><div><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd></div><?php endforeach; ?>
          <div><dt>Согласие</dt><dd><?= h(ru_date($l['consent_at'])) ?>, ред. <?= h($l['consent_version']) ?></dd></div></dl>
        <form method="post" class="a-btns"><?= csrf_field() ?><button class="a-btn a-btn-ghost a-btn-sm" type="submit" name="action" value="resend">Отправить письмо ещё раз</button><?php if (is_owner()): ?><button class="a-link-btn a-danger" type="submit" name="action" value="delete" data-confirm="Удалить заявку №<?= $id ?> безвозвратно? Используйте, если человек попросил удалить свои данные.">Удалить</button><?php endif; ?></form>
      </section>
    </aside>
  </div>
  <?php
  a_foot(); return;
}

if ($sub === 'export') {
  require_once APP_DIR.'/lib/xlsx.php';
  $out = new AdminTableExport('avto-m-zayavki-'.date('Y-m-d'), 'Заявки',
    ['№', 'Дата', 'Тип', 'Статус', 'Имя', 'Телефон', 'Почта', 'Автомобиль', 'Детали', 'Комментарий']);
  foreach (q('SELECT l.id,l.created_at,l.kind,l.status,l.name,l.phone,l.email,l.car,l.items,l.comment,n.day,n.seq
              FROM leads l LEFT JOIN lead_numbers n ON n.lead_id=l.id ORDER BY l.id DESC') as $l) {
    $number = $l['day'] ? date('jmy',strtotime($l['day'])).'-'.$l['seq'] : (string)$l['id'];
    $items = json_decode($l['items'] ?: '[]', true);
    $parts = [];
    foreach (is_array($items) ? $items : [] as $item) {
      if (isset($item['sku'])) $parts[] = $item['sku'].' × '.($item['qty'] ?? 1);
    }
    $out->row([$number, $l['created_at'], $kinds[$l['kind']] ?? $l['kind'], $statuses[$l['status']] ?? $l['status'],
      $l['name'], $l['phone'], $l['email'], $l['car'], implode(', ', $parts), $l['comment']]);
  }
  $out->download();
}

$st = (string)($_GET['status'] ?? '');
$qs = trim((string)($_GET['q'] ?? ''));
$where = []; $p = [];
if (isset($statuses[$st])) { $where[] = 'status = ?'; $p[] = $st; }
$kind=(string)($_GET['kind'] ?? '');
if(isset($kinds[$kind])) { $where[]='kind=?'; $p[]=$kind; }
$day=(string)($_GET['day'] ?? '');
if(preg_match('~^\d{4}-\d{2}-\d{2}$~D',$day)){ $where[]='substr(created_at,1,10)=?'; $p[]=$day; }
if ($qs !== '') { $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ? OR items LIKE ? OR car LIKE ? OR vin LIKE ? OR id IN(SELECT lead_id FROM lead_numbers WHERE CAST(strftime(\'%d\',day) AS INTEGER)||strftime(\'%m\',day)||substr(day,3,2)||\'-\'||seq=?))'; $lk = '%' . $qs . '%'; array_push($p,$lk,$lk,$lk,$lk,$lk,$lk,$qs); }
$rows = q_all('SELECT * FROM leads' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 300', $p);
$cnt = array_column(q_all('SELECT status, COUNT(*) AS n FROM leads GROUP BY status'), 'n', 'status');
a_head('Заявки', '/leads');
?>
<div class="a-page-head"><div><h1>Заявки</h1><?php if (is_owner()): ?><p class="a-muted">Копия каждой заявки приходит на почту: <?= h(site('notify_emails')) ?></p><?php endif; ?></div><div class="a-head-btns lead-exports"><a class="a-btn a-btn-ghost" href="/admin/leads/export">Выгрузить CSV</a><a class="a-btn a-btn-ghost" href="/admin/leads/export?format=xlsx"><span>Выгрузить в Excel</span></a></div></div>
<div class="a-tabs"><a href="/admin/leads"<?= $st === '' ? ' aria-current="page"' : '' ?>>Все <small><?= array_sum($cnt) ?></small></a><?php foreach ($statuses as $k => $v): ?><a href="/admin/leads?status=<?= $k ?>"<?= $st === $k ? ' aria-current="page"' : '' ?>><?= h($v) ?> <small><?= (int)($cnt[$k] ?? 0) ?></small></a><?php endforeach; ?></div>
<form class="a-filters" method="get"><?php if ($st): ?><input type="hidden" name="status" value="<?= h($st) ?>"><?php endif; ?><input aria-label="Дата заявки" type="date" name="day" value="<?= h($day) ?>"><select name="kind" aria-label="Тип заявки"><option value="">Все типы</option><?php foreach($kinds as $key=>$label): ?><option value="<?= h($key) ?>" <?= $key===$kind?'selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select><label class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($qs) ?>" placeholder="Имя, телефон, артикул или машина"></label><button class="a-btn a-btn-soft">Найти</button></form>
<?php if (!$rows): ?><div class="a-card a-empty"><p>Заявок нет.</p></div><?php else: ?>
<div class="a-card a-card-flush"><ul class="a-plist">
  <?php foreach ($rows as $l): $its = json_decode($l['items'] ?: '[]', true); ?>
  <li class="a-prow a-lead-row<?= $l['status'] === 'new' ? ' is-new' : '' ?>"><a class="a-prow-main" href="/admin/leads/<?= (int)$l['id'] ?>"><b>№<?= h(lead_number($l['id'])) ?> · <?= h($l['name']) ?> · <?= h($l['phone']) ?></b><small><?= h($kinds[$l['kind']] ?? '') ?><?= $its ? ' · ' . h(implode(', ', array_map(fn($i) => $i['sku'], $its))) : '' ?><?= $l['car'] ? ' · ' . h($l['car']) : '' ?> · <?= h(ru_date($l['created_at'])) ?></small></a><span class="a-pill a-st-<?= h($l['status']) ?>"><?= h($statuses[$l['status']] ?? $l['status']) ?></span></li>
  <?php endforeach; ?>
</ul></div>
<?php endif;
a_foot();
