<?php
/** Профиль текущего сотрудника и управление доступом к разделам. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

$profile = $sec === 'account';
if (!$profile && !is_owner()) not_found();
$view = $profile ? 'account' : (isset($_GET['transfer']) ? 'transfer' : (isset($_GET['new']) ? 'add' : (isset($_GET['edit']) ? 'edit' : 'list')));
$error = '';
$action = '';
$id = (int)($_GET['edit'] ?? 0);
$input = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$permissions = static function (): array {
  $values = $_POST['permissions'] ?? [];
  if (!is_array($values) || count(array_filter($values, 'is_string')) !== count($values)) {
    throw new DomainException('Выберите доступные разделы из списка.');
  }
  return $values;
};
$password = static function () use ($input): string {
  if ($input('password') === '') throw new DomainException('Укажите новый пароль.');
  if ($input('password') !== $input('password2')) throw new DomainException('Пароли не совпадают. Введите новый пароль ещё раз в обоих полях.');
  return $input('password');
};

if (a_require_post()) {
  $action = $profile ? 'password' : $input('action');
  $id = filter_var($input('id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
  try {
    if ($profile) {
      admin_change_password($input('current'), $password(), trim($input('name')));
      flash('Пароль изменён. На других устройствах потребуется войти заново. Если вы получали уведомления о заявках, включите их снова.');
      redirect('/admin/account');
    }
    switch ($action) {
      case 'add':
        $view = 'add';
        admin_create_manager(trim($input('login')), trim($input('name')), $password(), $permissions());
        flash('Менеджер добавлен. Передайте ему данные для входа защищённым способом.');
        break;
      case 'edit':
        $view = 'edit';
        admin_update_manager($id, trim($input('name')), $permissions());
        flash('Данные менеджера сохранены.');
        break;
      case 'reset':
        $view = 'edit';
        admin_reset_manager_password($id, $password());
        flash('Пароль обновлён. Менеджеру нужно войти заново.');
        break;
      case 'toggle':
        $view = 'edit';
        if (!in_array($input('active'), ['0','1'], true)) throw new DomainException('Выберите действие с доступом.');
        $active = $input('active') === '1';
        admin_manager_active($id, $active);
        flash($active ? 'Доступ менеджера включён.' : 'Доступ менеджера отключён. Его сеансы завершены.');
        break;
      case 'delete':
        $view = 'edit';
        if ($input('confirm_delete') !== '1') throw new DomainException('Подтвердите удаление менеджера.');
        admin_delete_manager($id);
        flash('Учётная запись менеджера удалена.');
        break;
      case 'transfer':
        $view = 'transfer';
        if ($input('confirm_transfer') !== '1') throw new DomainException('Подтвердите, что передаёте свои права владельца.');
        admin_transfer_owner($id, trim($input('login')), $input('current'));
        redirect('/admin/login?transferred=1');
        break;
      default:
        throw new DomainException('Действие не найдено. Обновите страницу.');
    }
    redirect('/admin/users');
  } catch (DomainException $e) {
    $error = $e->getMessage();
  }
}

$all = admin_permissions();
$member = null;
if ($view === 'edit') {
  $member = q_one("SELECT id,login,name,active,role,permissions FROM users WHERE id=? AND role='manager'", [$id]);
  if (!$member) {
    flash(h($error ?: 'Менеджер не найден. Обновите список сотрудников.'), 'err');
    redirect('/admin/users');
  }
}
$summary = static function (array $user) use ($all): string {
  if ($user['role'] === 'owner') return 'Все разделы';
  $labels = array_intersect_key($all, array_flip(admin_user_permissions($user)));
  return $labels ? implode(', ', $labels) : 'Только профиль и справка';
};
$pair = static function (bool $generate = true): void {
  $options = ['type'=>'password', 'required'=>true, 'attrs'=>' autocomplete="new-password" minlength="10" aria-describedby="password-help"']; ?>
  <div data-password-pair>
    <p class="a-hint" id="password-help">От 10 символов, максимум 72 байта. Кириллица занимает по два байта на букву.</p>
    <div class="a-row2">
      <?= a_field('password', 'Новый пароль', '', $options) ?>
      <?= a_field('password2', 'Повторите пароль', '', $options) ?>
    </div>
    <div class="team-password-tools">
      <button type="button" class="a-btn a-btn-ghost" data-password-show hidden>Показать пароль</button>
      <?php if ($generate): ?><button type="button" class="a-btn a-btn-soft" data-password-generate hidden>Сгенерировать пароль</button><?php endif; ?>
    </div>
    <?php if ($generate): ?><p class="a-hint">Сохраните пароль перед отправкой формы. После сохранения посмотреть его здесь будет нельзя.</p><?php endif; ?>
  </div>
<?php };
$current = static function () use ($u): void { ?>
  <input type="hidden" name="username" autocomplete="username" value="<?= h($u['login']) ?>">
  <?= a_field('current', 'Ваш текущий пароль', '', ['type'=>'password', 'required'=>true, 'attrs'=>' autocomplete="current-password"']) ?>
<?php };
$title = match ($view) {
  'account' => 'Мой профиль',
  'add' => 'Добавить менеджера',
  'edit' => 'Доступ менеджера',
  'transfer' => 'Передать права владельца',
  default => 'Менеджеры',
};
a_head($title, $profile ? '/account' : '/users');
?>
<div class="team">
  <div class="a-page-head">
    <div>
      <?php if (!$profile && $view !== 'list'): ?><a class="a-back" href="/admin/users"><?= a_icon('arrow-left') ?>Менеджеры</a><?php endif; ?>
      <h1><?= h($title) ?></h1>
      <?php if ($profile): ?><p><?= h($u['login']) ?> · <?= is_owner() ? 'Владелец' : 'Менеджер' ?></p>
      <?php elseif ($member): ?><p><?= h($member['login']) ?> · <?= $member['active'] ? 'Доступ включён' : 'Доступ отключён' ?></p>
      <?php elseif ($view === 'list'): ?><p>Каждый сотрудник входит со своим логином и паролем.</p><?php endif; ?>
    </div>
    <?php if ($view === 'list'): ?>
      <div class="a-head-btns">
        <a class="a-btn a-btn-ghost" href="/admin/users?transfer=1">Передать права владельца</a>
        <a class="a-btn a-btn-primary" id="a-add-user" href="/admin/users?new=1"><?= a_icon('plus') ?>Добавить менеджера</a>
      </div>
    <?php elseif ($profile && is_owner()): ?>
      <div class="a-head-btns">
        <a class="a-btn a-btn-ghost" href="/admin/users">Менеджеры</a>
        <a class="a-btn a-btn-soft" href="/admin/users?transfer=1">Передать права владельца</a>
      </div>
    <?php endif; ?>
  </div>
  <?php if ($error !== ''): ?><div class="a-flash a-flash-err" role="alert" tabindex="-1" autofocus><?= a_icon('alert') ?><span><?= h($error) ?></span></div><?php endif; ?>

  <?php if ($profile): ?>
    <form method="post" action="/admin/account" class="a-card a-narrow" data-dirty-guard>
      <?= csrf_field() ?>
      <h2>Смена пароля</h2>
      <?= a_field('name', 'Имя в админке', $error ? $input('name') : $u['name'], ['required'=>true, 'attrs'=>' autocomplete="name"']) ?>
      <?php $current(); $pair(false); ?>
      <div class="a-btns"><button class="a-btn a-btn-primary" type="submit">Сменить пароль</button></div>
      <p class="a-hint">Сеансы на других устройствах завершатся.<?php if (admin_can('leads')): ?> Уведомления о заявках нужно будет подключить заново.<?php endif; ?></p>
    </form>
    <section class="a-card a-narrow"><h2>Мой доступ</h2><p><?= h($summary($u)) ?></p>
      <?php if (!is_owner()): ?><p class="a-hint">Для изменения прав обратитесь к владельцу.</p><?php endif; ?>
    </section>
  <?php elseif ($view === 'list'): ?>
    <div class="a-card a-card-flush">
      <ul class="a-plist" aria-label="Сотрудники">
        <?php foreach (q_all("SELECT id,login,name,role,permissions,active,last_login FROM users ORDER BY role='owner' DESC,active DESC,name COLLATE NOCASE") as $person):
          $me = (int)$person['id'] === (int)$u['id']; ?>
          <li class="a-prow team-person">
            <span class="a-avatar" aria-hidden="true"><?= h(mb_substr($person['name'], 0, 1)) ?></span>
            <div>
              <b><?= h($person['name']) ?><?= $me ? ' · Вы' : '' ?></b>
              <p><?= h($person['login']) ?> · <?= $person['role'] === 'owner' ? 'Владелец' : 'Менеджер' ?><?= !$person['active'] ? ' · Доступ отключён' : '' ?></p>
              <p class="a-hint"><?= h($summary($person)) ?></p>
            </div>
            <p class="a-hint"><?= $person['last_login'] ? 'Вход ' . h(ru_date($person['last_login'])) : 'Входов пока нет' ?></p>
            <?php if ($me): ?><a class="a-btn a-btn-soft" href="/admin/account">Мой профиль</a>
            <?php elseif ($person['role'] === 'manager'): ?><a class="a-btn a-btn-ghost" href="/admin/users?edit=<?= (int)$person['id'] ?>" aria-label="Изменить доступ <?= h($person['login']) ?>">Изменить</a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

  <?php elseif ($view === 'transfer'):
    $options = [''=>'Выберите менеджера'];
    foreach (q_all("SELECT id,login,name FROM users WHERE role='manager' AND active=1 ORDER BY name COLLATE NOCASE") as $row) {
      $options[$row['id']] = $row['name'] . ' · ' . $row['login'];
    } ?>
    <form method="post" action="/admin/users?transfer=1" class="a-card a-narrow" id="team-transfer" data-dirty-guard>
      <?= csrf_field() ?><input type="hidden" name="action" value="transfer">
      <?php if (count($options) === 1): ?>
        <p>Передать права можно действующему менеджеру. Создайте его учётную запись или включите доступ в списке сотрудников.</p>
        <div class="a-btns"><a class="a-btn a-btn-primary" href="/admin/users?new=1">Добавить менеджера</a><a class="a-btn a-btn-ghost" href="/admin/users">К списку</a></div>
      <?php else: ?>
        <p class="a-flash a-flash-warn"><?= a_icon('alert') ?><span>Менеджер получит полный доступ. Вы станете менеджером с доступом только к профилю и справке. Оба сотрудника должны будут войти заново.</span></p>
        <?php if ((int)q_val("SELECT COUNT(*) FROM users WHERE role='owner' AND active=1") > 1): ?>
          <p class="a-hint">Вы передаёте только свои права. У других владельцев они сохранятся.</p>
        <?php endif; ?>
        <?= a_field('id', 'Новый владелец', $id, ['type'=>'select','options'=>$options,'required'=>true]) ?>
        <?= a_field('login', 'Введите логин выбранного менеджера', $input('login'), ['required'=>true,'attrs'=>' autocomplete="off" autocapitalize="off" spellcheck="false"']) ?>
        <?php $current(); ?>
        <label class="team-confirm"><input type="checkbox" name="confirm_transfer" value="1" required>Я передаю права владельца и теряю доступ к управлению сайтом.</label>
        <div class="a-btns"><button type="submit" class="a-btn a-btn-primary">Передать права и выйти</button><a class="a-btn a-btn-ghost" href="/admin/users">Отмена</a></div>
      <?php endif; ?>
    </form>

  <?php else:
    $editing = $view === 'edit';
    $resubmit = $error && in_array($action, ['edit','add'], true);
    $selected = $resubmit ? array_filter((array)($_POST['permissions'] ?? []), 'is_string') : ($member ? admin_user_permissions($member) : []);
    $explain = [
      'products'=>'Карточки, цены, импорт из таблиц и публикация товаров.',
      'marketplaces'=>'Ссылки и оформление кнопок покупки. Ключи API доступны владельцу.',
      'avito'=>'Объявления, проверка и отправка на Авито. Размещение может быть платным.',
      'references'=>'Категории, марки, автомобили и характеристики.',
      'pages'=>'Тексты, страницы сайта и изображения.',
      'news'=>'Материалы и публикация новостей.',
      'leads'=>'Контактные данные покупателей, обращения и уведомления.',
      'settings'=>'Контакты, реквизиты и Метрика. Ключи, почта и подтверждение домена доступны владельцу.',
      'history'=>'Журнал правок. Для восстановления товаров нужен доступ к товарам.',
    ];
    $endpoint = $editing ? '/admin/users?edit=' . $id : '/admin/users?new=1'; ?>
    <form class="a-card" method="post" action="<?= h($endpoint) ?>" id="team-editor" data-dirty-guard>
      <?= csrf_field() ?><input type="hidden" name="action" value="<?= $editing ? 'edit' : 'add' ?>">
      <?php if ($editing): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>
      <div class="a-row2">
        <?= a_field('name', 'Имя в админке', $resubmit ? $input('name') : ($member['name'] ?? ''), ['required'=>true, 'attrs'=>' autocomplete="off"']) ?>
        <?php if (!$editing): ?><?= a_field('login', 'Логин для входа', $input('login'), ['required'=>true, 'attrs'=>' autocomplete="off" autocapitalize="off" spellcheck="false" minlength="2" maxlength="64"', 'hint'=>'От 2 до 64 знаков. Буквы, цифры и знаки . _ + @ - без пробелов.']) ?><?php endif; ?>
      </div>
      <?php if (!$editing) $pair(); ?>
      <fieldset class="team-rights">
        <legend>Доступ к разделам</legend>
        <p class="a-hint">Без отметок доступны только профиль и справка.<?= $editing ? ' После изменения прав менеджеру нужно войти заново.' : '' ?></p>
        <div class="team-options">
          <?php foreach ($all as $key => $label): ?>
            <label><input type="checkbox" name="permissions[]" value="<?= h($key) ?>"<?= in_array($key, $selected, true) ? ' checked' : '' ?>>
              <span><b><?= h($label) ?></b><small><?= h($explain[$key] ?? '') ?></small></span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <div class="a-btns">
        <button type="submit" class="a-btn a-btn-primary"><?= $editing ? 'Сохранить изменения' : 'Добавить менеджера' ?></button>
        <a class="a-btn a-btn-ghost" href="/admin/users">Отмена</a>
      </div>
    </form>
    <?php if ($member): ?>
      <section class="a-card">
        <h2>Вход в админку</h2>
        <details class="team-action"<?= $action === 'reset' && $error ? ' open' : '' ?>>
          <summary>Задать новый пароль</summary>
          <form method="post" action="<?= h($endpoint) ?>" data-dirty-guard>
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="reset">
            <input type="hidden" name="username" autocomplete="username" value="<?= h($member['login']) ?>">
            <?php $pair(); ?>
            <div class="a-btns"><button class="a-btn a-btn-primary" type="submit">Сменить пароль менеджера</button></div>
            <p class="a-hint">Прежний пароль перестанет работать, открытые сеансы завершатся.</p>
          </form>
        </details>
        <form method="post" action="<?= h($endpoint) ?>" class="team-action">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="toggle">
          <input type="hidden" name="active" value="<?= $member['active'] ? '0' : '1' ?>">
          <button type="submit" class="a-btn a-btn-ghost"<?= $member['active'] ? ' data-confirm="Завершить сеансы менеджера и закрыть ему вход в админку?"' : '' ?>><?= $member['active'] ? 'Отключить доступ' : 'Включить доступ' ?></button>
          <p class="a-hint">При отключении сохраняются учётная запись и выбранные разделы.</p>
        </form>
        <details class="team-action">
          <summary>Удалить менеджера</summary>
          <form method="post" action="<?= h($endpoint) ?>">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="delete">
            <label class="team-confirm"><input type="checkbox" name="confirm_delete" value="1" required>Удалить учётную запись «<?= h($member['login']) ?>». История правок сохранится.</label>
            <button type="submit" class="a-link-btn a-danger">Удалить безвозвратно</button>
          </form>
        </details>
      </section>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php a_foot();
